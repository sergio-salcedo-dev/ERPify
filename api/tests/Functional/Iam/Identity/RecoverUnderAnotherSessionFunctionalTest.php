<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Identity;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Erpify\Iam\Identity\Domain\Entity\PasswordResetToken;
use Erpify\Iam\Identity\Domain\Entity\RecoverySecret;
use Erpify\Iam\Identity\Infrastructure\Http\CompletePasswordResetController;
use Erpify\Iam\Identity\Infrastructure\Http\RedeemRecoverySecretController;
use Erpify\Iam\Identity\Infrastructure\Security\SessionTagHeader;
use Erpify\Shared\Clock\Domain\Clock;
use Erpify\Shared\Token\Domain\SingleUseToken;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\DataFixtures\UserFixtureFactory;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Functional\AuthenticatesFunctionalRequests;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Support\Database\OwnerConnection;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Somebody recovers their account from a browser signed in to another organization. That session puts its
 * organization in context, and nothing written about the person may name it.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") a person, their two credentials and another session
 */
#[CoversClass(CompletePasswordResetController::class)]
#[CoversClass(RedeemRecoverySecretController::class)]
final class RecoverUnderAnotherSessionFunctionalTest extends WebTestCase
{
    use AuthenticatesFunctionalRequests;
    use ResolvesContainerServices;

    private const string SESSION_OF = FixedTenantContext::ORGANIZATION_ID;

    private const string MEMBER_OF = FixedTenantContext::OTHER_ORGANIZATION_ID;

    private KernelBrowser $client;

    private Connection $owner;

    private EntityManagerInterface $entityManager;

    private string $person;

    private string $personsSession;

    #[Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->entityManager = $this->service(EntityManagerInterface::class);
        $this->owner = OwnerConnection::beside($this->service(Connection::class));
        $this->empty();
        $this->person = Uuid::generate();
        $this->entityManager->persist(UserFixtureFactory::create(
            $this->person,
            'recovers-elsewhere@erpify.test',
            'the-password-they-forgot',
        ));
        $this->entityManager->flush();
        $this->seatMember($this->person, self::MEMBER_OF);
        $this->personsSession = Uuid::generate();
        $this->owner->executeStatement(
            'INSERT INTO iam_session (id, user_id, organization_id, status, device, expires_at, created_at, '
            . "updated_at) VALUES (?, ?, ?, 'ACTIVE', 'theirs', now() + interval '99 years', now(), now())",
            [$this->personsSession, $this->person, self::MEMBER_OF],
        );
        $this->authenticateClient($this->client);
        $this->owner->executeStatement('TRUNCATE event_store, audit_log');
    }

    protected function tearDown(): void
    {
        $this->empty();
        parent::tearDown();
    }

    #[Test]
    public function aPasswordResetSignsThePersonInToTheirOwnOrganization(): void
    {
        $id = Uuid::generate();
        $secret = SingleUseToken::mint($this->service(Clock::class)->now()->modify('+1 hour'));
        $this->entityManager->persist(PasswordResetToken::issue($id, $this->person, $secret->token));
        $this->entityManager->flush();

        $this->post('/api/v1/backoffice/reset-password', [
            'token' => $id . '.' . $secret->plaintext(),
            'password' => 'a-brand-new-strong-password',
        ]);

        $this->assertSignedInAnewToTheirOwnOrganization();
        $this->assertNothingNamesTheOrganizationOfTheBrowser();
    }

    #[Test]
    public function aRedeemedRecoverySecretSignsThePersonInToTheirOwnOrganization(): void
    {
        $generated = RecoverySecret::mint($this->person, $this->service(Clock::class)->now());
        $this->entityManager->persist($generated->secret);
        $this->entityManager->flush();

        $this->post('/api/v1/backoffice/recovery/redeem', ['secret' => $generated->plaintext()]);

        $this->assertSignedInAnewToTheirOwnOrganization();
        $this->assertNothingNamesTheOrganizationOfTheBrowser();
    }

    /** An event about a person names no organization at all. */
    private function assertNothingNamesTheOrganizationOfTheBrowser(): void
    {
        $this->assertSame(
            [null],
            $this->owner->fetchFirstColumn(
                'SELECT DISTINCT tenant_id FROM event_store WHERE aggregate_id = ?',
                [$this->person],
            ),
        );
        // Neither the log of events nor that of acts says it anywhere else.
        $this->assertSame([0, 0], [$this->rowsNaming('event_store'), $this->rowsNaming('audit_log')]);
    }

    private function rowsNaming(string $log): mixed
    {
        return $this->owner->fetchOne(
            \sprintf('SELECT COUNT(*) FROM %1$s WHERE to_jsonb(%1$s)::text LIKE ?', $log),
            ['%' . self::SESSION_OF . '%'],
        );
    }

    private function assertSignedInAnewToTheirOwnOrganization(): void
    {
        $sessions = $this->owner->fetchAllKeyValue(
            'SELECT id, status FROM iam_session WHERE user_id = ?',
            [$this->person],
        );
        $this->assertCount(2, $sessions);
        $this->assertSame('REVOKED', $sessions[$this->personsSession] ?? null);
        $this->assertContains('ACTIVE', $sessions);
        $this->assertSame(
            [self::MEMBER_OF],
            $this->owner->fetchFirstColumn(
                'SELECT DISTINCT organization_id FROM iam_session WHERE user_id = ?',
                [$this->person],
            ),
        );
        // The cookie the browser was left with is theirs.
        $this->client->request(Request::METHOD_GET, '/api/v1/me');
        self::assertResponseIsSuccessful();
        $this->assertStringContainsString($this->person, (string) $this->client->getResponse()->getContent());
    }

    /**
     * @param array<string, string> $body
     */
    private function post(string $path, array $body): void
    {
        $this->client->request(
            Request::METHOD_POST,
            $path,
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ORIGIN' => 'http://localhost',
                'HTTP_X_CSRF_TOKEN' => 'a-32-char-stateless-csrf-nonce!!',
                'HTTP_X_SESSION_TAG' => 'of the page of whoever is signed in',
            ],
            content: (string) \json_encode($body),
        );
        $response = $this->client->getResponse();
        $this->assertSame(Response::HTTP_NO_CONTENT, $response->getStatusCode(), (string) $response->getContent());
        $this->assertTrue($response->headers->has(SessionTagHeader::NAME), 'the page goes on with its old tag');
    }

    private function empty(): void
    {
        $this->owner->executeStatement(
            'TRUNCATE iam_invitation, iam_session, membership, organization, identity_user, event_store, audit_log, '
            . 'identity_password_reset_token, identity_recovery_secret CASCADE',
        );
    }
}
