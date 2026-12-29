<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Invitation;

use Doctrine\DBAL\Connection;
use Erpify\Iam\Identity\Application\JoinOrganization;
use Erpify\Iam\Identity\Application\SecondStep;
use Erpify\Iam\Identity\Domain\HashedPassword;
use Erpify\Iam\Identity\Domain\Repository\UserRepository;
use Erpify\Iam\Invitation\Application\AcceptanceProof;
use Erpify\Iam\Invitation\Application\AcceptInvitation;
use Erpify\Iam\Invitation\Application\SendInvitation;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Tenancy\Infrastructure\ScopedTenantContext;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\DataFixtures\UserFixtureFactory;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Functional\AuthenticatesFunctionalRequests;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Support\Database\OwnerConnection;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * An organization invites two addresses, one that has an account in another organization and one that nobody has, and
 * both accept. What it can ask afterwards, by the id each pending row had, answers the same for the two.
 *
 * The age of the ids says more than that, and is not asserted: a person whose id is older than the invitation existed
 * before it.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") a whole flow over HTTP, across the three contexts it writes in
 */
#[CoversClass(AcceptInvitation::class)]
#[CoversClass(JoinOrganization::class)]
final class WhetherAnAddressHadAnAccountFunctionalTest extends WebTestCase
{
    use AuthenticatesFunctionalRequests;
    use ResolvesContainerServices;

    private const string KNOWN = 'known@erpify.test';

    private const string FRESH = 'fresh@erpify.test';

    private KernelBrowser $client;

    private Connection $owner;

    /** @var array<string, string> what the register showed each address by while it was pending */
    private array $pendingIds = [];

    #[Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->owner = OwnerConnection::beside($this->service(Connection::class));
        $this->empty();

        $account = Uuid::generate();
        $user = UserFixtureFactory::create($account, self::KNOWN, 'the-password-of-the-account');
        $user->pullDomainEvents();
        $this->service(UserRepository::class)->save($user);
        $this->seatMember($account, FixedTenantContext::OTHER_ORGANIZATION_ID);

        $this->join(self::KNOWN, AcceptanceProof::ofAccount(
            static fn (string $accountId): SecondStep => SecondStep::notRequired($accountId),
        ));
        $this->join(self::FRESH, AcceptanceProof::withNewPassword(
            static fn (): HashedPassword => HashedPassword::fromHash('chosen-now'),
        ));
        $this->authenticateAdminClient($this->client);
    }

    protected function tearDown(): void
    {
        $this->empty();
        parent::tearDown();
    }

    /**
     * @param array<string, mixed>|null $body
     */
    #[Test]
    #[DataProvider('provideTheIdOfThePendingRowIsNobodysInEitherCaseCases')]
    public function theIdOfThePendingRowIsNobodysInEitherCase(string $method, string $path, ?array $body = null): void
    {
        $answers = [];

        foreach ($this->pendingIds as $id) {
            $this->client->request(
                $method,
                '/api/v1/backoffice/users/' . $id . $path,
                server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
                content: null === $body ? null : \json_encode($body, JSON_THROW_ON_ERROR),
            );
            $response = $this->client->getResponse();
            $problem = \json_decode((string) $response->getContent(), true);
            $answers[] = [$response->getStatusCode(), \is_array($problem) ? $problem['type'] ?? null : null];
        }

        $this->assertCount(2, $answers);
        $this->assertSame($answers[0], $answers[1]);
        $this->assertSame(404, $answers[0][0], 'the request has to get as far as asking whose the id is');
    }

    /** @return iterable<string, array{0: string, 1: string, 2?: array<string, mixed>}> */
    public static function provideTheIdOfThePendingRowIsNobodysInEitherCaseCases(): iterable
    {
        $proof = ['currentPassword' => 'functional-password'];

        yield 'read' => [Request::METHOD_GET, ''];
        yield 'roles' => [Request::METHOD_PATCH, '/roles', ['roles' => ['EDITOR'], ...$proof]];
        yield 'status' => [Request::METHOD_PATCH, '/status', ['status' => 'SUSPENDED', ...$proof]];
        yield 'erase' => [Request::METHOD_POST, '/erase', $proof];
        yield 'unlock' => [Request::METHOD_POST, '/unlock'];
        yield 'second factor' => [Request::METHOD_POST, '/second-factor/reset', $proof];
        yield 'avatar' => [Request::METHOD_GET, '/avatar'];
        yield 'send again' => [Request::METHOD_POST, '/invitation/resend'];
        yield 'take back' => [Request::METHOD_DELETE, '/invitation'];
    }

    /** The trail is the organization's to read, and it goes from the invitation to the person. */
    #[Test]
    public function theTrailComparesNobodyWithTheIdOfThePendingRow(): void
    {
        $joined = $this->owner->fetchFirstColumn(
            "SELECT resource_id FROM audit_log WHERE action = 'USER_JOINED' AND metadata->>'invitation_id' IS NOT NULL"
            . " AND organization_id = '" . FixedTenantContext::ORGANIZATION_ID . "'",
        );

        $this->assertCount(2, $joined);

        foreach ($this->pendingIds as $pendingId) {
            $this->assertNotContains($pendingId, $joined);
        }
    }

    private function join(string $address, AcceptanceProof $proof): void
    {
        $this->enterOrganization();
        $token = $this->service(SendInvitation::class)->invite($address, Role::VIEWER)->acceptToken;
        $this->service(ScopedTenantContext::class)->reset();
        $pendingId = $this->owner->fetchOne('SELECT invited_user_id FROM iam_invitation WHERE address = ?', [$address]);
        $this->assertIsString($pendingId);
        $this->pendingIds[$address] = $pendingId;
        $this->service(AcceptInvitation::class)->accept($token, $proof);
    }

    private function empty(): void
    {
        $this->owner->executeStatement(
            'TRUNCATE iam_invitation, iam_session, membership, organization, identity_user, event_store, audit_log '
            . 'CASCADE',
        );
    }
}
