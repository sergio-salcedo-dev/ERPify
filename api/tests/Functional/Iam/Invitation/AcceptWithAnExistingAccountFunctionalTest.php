<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Invitation;

use Doctrine\DBAL\Connection;
use Erpify\Iam\Identity\Domain\Repository\UserRepository;
use Erpify\Iam\Identity\Infrastructure\Security\CurrentPasswordProofThrottle;
use Erpify\Iam\Invitation\Application\AcceptInvitation;
use Erpify\Iam\Invitation\Application\SendInvitation;
use Erpify\Iam\Invitation\Infrastructure\Http\AcceptInvitationController;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\ErrorContract\Domain\Exception\RateLimitExceeded;
use Erpify\Shared\Tenancy\Infrastructure\ScopedTenantContext;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\DataFixtures\UserFixtureFactory;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Functional\Iam\Identity\SeatsAnEnabledSecondFactor;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Functional\SeatsAnOrganization;
use Erpify\Tests\Support\Database\OwnerConnection;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * An organization invites an address that already has an account, a member of another one. The link proves the mailbox
 * and nothing else, so it opens the account to nobody: what opens it is what signs its holder in.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") a whole flow over HTTP, across the three contexts it writes in
 */
#[CoversClass(AcceptInvitation::class)]
#[CoversClass(AcceptInvitationController::class)]
final class AcceptWithAnExistingAccountFunctionalTest extends WebTestCase
{
    use ResolvesContainerServices;
    use SeatsAnEnabledSecondFactor;
    use SeatsAnOrganization;

    private const string PASSWORD = 'the-password-of-the-account';

    private const string ELSEWHERE = FixedTenantContext::OTHER_ORGANIZATION_ID;

    private const string INVITED_BY = FixedTenantContext::ORGANIZATION_ID;

    private KernelBrowser $client;

    private Connection $owner;

    private string $person;

    private string $token;

    #[Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->owner = OwnerConnection::beside($this->service(Connection::class));
        $this->empty();

        $this->person = Uuid::generate();
        // A budget is kept by the account, so each test spends its own.
        $email = 'known-' . \str_replace('-', '', $this->person) . '@erpify.test';
        $user = UserFixtureFactory::create($this->person, $email, self::PASSWORD);
        $user->pullDomainEvents();
        $this->service(UserRepository::class)->save($user);
        $this->seatMember($this->person, self::ELSEWHERE, [Role::ADMIN->value]);

        $this->enterOrganization(self::INVITED_BY);
        $this->token = $this->invite($email);
    }

    protected function tearDown(): void
    {
        $this->empty();
        parent::tearDown();
    }

    #[Test]
    public function theLinkAndAPasswordOfItsHoldersChoiceChangeNothing(): void
    {
        $before = $this->everythingOfTheAccount();

        $this->accept(['password' => 'chosen-by-whoever-reads-the-mail']);

        $this->assertRefused(Response::HTTP_CONFLICT, 'invitation-for-existing-account');
        $this->assertSame($before, $this->everythingOfTheAccount());

        // The link is still good for whoever does hold the account.
        $this->accept(['currentPassword' => self::PASSWORD]);
        $this->assertAnswered(Response::HTTP_NO_CONTENT);
    }

    #[Test]
    public function thePasswordOfTheAccountJoinsItAndSignsItInThereWithNothingElseChanged(): void
    {
        $identity = $this->identity();

        $this->accept(['currentPassword' => self::PASSWORD]);

        $this->assertAnswered(Response::HTTP_NO_CONTENT);
        $this->assertSame($identity, $this->identity());
        $this->assertSame(
            [self::INVITED_BY => 'ACTIVE ["VIEWER"]', self::ELSEWHERE => 'ACTIVE ["ADMIN"]'],
            $this->owner->fetchAllKeyValue(
                "SELECT organization_id, concat_ws(' ', status, roles) FROM membership WHERE user_id = ? "
                . 'ORDER BY organization_id',
                [$this->person],
            ),
        );
        $this->assertSame(
            [self::INVITED_BY],
            $this->owner->fetchFirstColumn(
                'SELECT organization_id FROM iam_session WHERE user_id = ?',
                [$this->person],
            ),
        );
        $this->assertSame(
            [['ACCEPTED', $this->person, null, null]],
            $this->owner->fetchAllNumeric('SELECT status, invited_user_id, address, roles FROM iam_invitation'),
        );
        $this->assertSame(
            ['USER_JOINED', 'USER_ROLES_GRANTED'],
            $this->owner->fetchFirstColumn(
                'SELECT action FROM audit_log WHERE resource_id = ? AND organization_id = ? ORDER BY action',
                [$this->person, self::INVITED_BY],
            ),
        );
    }

    /** With a new address the same answer, so the credentials of an account say nothing of whether there is one. */
    #[Test]
    public function aWrongPasswordAndAnAddressWithNoAccountAreAnsweredAlike(): void
    {
        $before = $this->everythingOfTheAccount();
        $this->accept(['currentPassword' => 'not-the-password']);
        $this->assertRefused(Response::HTTP_FORBIDDEN, 'invalid-current-password');
        $this->assertSame($before, $this->everythingOfTheAccount());

        $this->enterOrganization(self::INVITED_BY);
        $this->token = $this->invite('nobody-has-it@erpify.test');
        $this->accept(['currentPassword' => self::PASSWORD]);
        $this->assertRefused(Response::HTTP_FORBIDDEN, 'invalid-current-password');
        $this->assertSame($before['identity'], $this->identity());
        $this->assertSame(1, $this->owner->fetchOne('SELECT COUNT(*) FROM identity_user'));
    }

    #[Test]
    public function anAccountWithASecondStepOwesItsCode(): void
    {
        $this->seatEnabledFactor($this->person);
        $before = $this->everythingOfTheAccount();

        $this->accept(['currentPassword' => self::PASSWORD]);
        $this->assertRefused(Response::HTTP_FORBIDDEN, 'invalid-second-factor-code');
        $this->accept(['currentPassword' => self::PASSWORD, 'code' => $this->wrongFactorCode()]);
        $this->assertRefused(Response::HTTP_FORBIDDEN, 'invalid-second-factor-code');
        $this->assertSame($before, $this->everythingOfTheAccount());

        $this->accept(['currentPassword' => self::PASSWORD, 'code' => $this->currentFactorCode()]);
        $this->assertAnswered(Response::HTTP_NO_CONTENT);
        $this->assertCount(2, $this->everythingOfTheAccount()['memberships']);
    }

    /** The budget every proof of that password shares, so a link in hand is no other place to go on guessing it. */
    #[Test]
    public function thePasswordIsNotWeighedOnceItsBudgetIsSpent(): void
    {
        $before = $this->everythingOfTheAccount();
        $budget = $this->service(CurrentPasswordProofThrottle::class);

        try {
            for ($spent = 0; $spent < 1000; ++$spent) {
                $budget->ensureWithinBudget($this->person);
            }

            $this->fail('the budget has no end');
        } catch (RateLimitExceeded) {
            // The pool is reset before every request after the first, so this one is the only one that meets it.
            $this->accept(['currentPassword' => self::PASSWORD]);
        }

        $this->assertAnswered(Response::HTTP_TOO_MANY_REQUESTS);
        $this->assertSame($before, $this->everythingOfTheAccount());
    }

    private function invite(string $address): string
    {
        $token = $this->service(SendInvitation::class)->invite($address, Role::VIEWER)->acceptToken;
        $this->service(ScopedTenantContext::class)->reset();

        return $token;
    }

    /**
     * @param array<string, string> $credentials
     */
    private function accept(array $credentials): void
    {
        $this->client->getCookieJar()->clear();
        $this->client->request(
            Request::METHOD_POST,
            '/api/v1/backoffice/invitations/accept',
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ORIGIN' => 'http://localhost',
                'HTTP_X_CSRF_TOKEN' => 'a-32-char-stateless-csrf-nonce!!',
            ],
            content: \json_encode(['token' => $this->token, ...$credentials], JSON_THROW_ON_ERROR),
        );
    }

    private function assertRefused(int $status, string $type): void
    {
        $this->assertAnswered($status);
        $this->assertStringContainsString(
            \sprintf('"type":"%s"', $type),
            (string) $this->client->getResponse()->getContent(),
        );
    }

    private function assertAnswered(int $status): void
    {
        $response = $this->client->getResponse();
        $this->assertSame($status, $response->getStatusCode(), (string) $response->getContent());
    }

    /**
     * @return array{identity: list<list<mixed>>, memberships: list<mixed>, sessions: mixed, invitation: list<mixed>}
     */
    private function everythingOfTheAccount(): array
    {
        return [
            'identity' => $this->identity(),
            'memberships' => $this->owner->fetchFirstColumn('SELECT organization_id FROM membership ORDER BY 1'),
            'sessions' => $this->owner->fetchOne('SELECT COUNT(*) FROM iam_session'),
            'invitation' => $this->owner->fetchFirstColumn('SELECT status FROM iam_invitation ORDER BY created_at'),
        ];
    }

    /**
     * @return list<list<mixed>>
     */
    private function identity(): array
    {
        return $this->owner->fetchAllNumeric('SELECT * FROM identity_user WHERE id = ?', [$this->person]);
    }

    private function empty(): void
    {
        $this->owner->executeStatement(
            'TRUNCATE iam_invitation, iam_session, membership, organization, identity_user, identity_totp_factor, '
            . 'event_store, audit_log CASCADE',
        );
    }
}
