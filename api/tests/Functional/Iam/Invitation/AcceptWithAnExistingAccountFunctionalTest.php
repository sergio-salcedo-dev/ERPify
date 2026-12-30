<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Invitation;

use DateInterval;
use Doctrine\DBAL\Connection;
use Erpify\Iam\Identity\Application\RecordRefusedAccountProof;
use Erpify\Iam\Identity\Application\SecondStep;
use Erpify\Iam\Identity\Domain\Entity\PasswordResetToken;
use Erpify\Iam\Identity\Domain\Exception\InvalidCurrentPassword;
use Erpify\Iam\Identity\Domain\Repository\PasswordResetTokenRepository;
use Erpify\Iam\Identity\Domain\Repository\UserRepository;
use Erpify\Iam\Identity\Infrastructure\Security\CurrentPasswordProofThrottle;
use Erpify\Iam\Invitation\Application\AcceptanceProof;
use Erpify\Iam\Invitation\Application\AcceptInvitation;
use Erpify\Iam\Invitation\Application\SendInvitation;
use Erpify\Iam\Invitation\Domain\Exception\InvitationForExistingAccount;
use Erpify\Iam\Invitation\Infrastructure\Http\AcceptInvitationController;
use Erpify\Iam\Invitation\Infrastructure\Security\InvitationAcceptThrottle;
use Erpify\Iam\Invitation\Infrastructure\Security\InvitationAccountProofThrottle;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Clock\Domain\Clock;
use Erpify\Shared\ErrorContract\Domain\Exception\RateLimitExceeded;
use Erpify\Shared\Tenancy\Infrastructure\ScopedTenantContext;
use Erpify\Shared\Token\Domain\SingleUseToken;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\DataFixtures\UserFixtureFactory;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Functional\AuthenticatesFunctionalRequests;
use Erpify\Tests\Functional\Iam\Identity\SeatsAnEnabledSecondFactor;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Support\Database\OwnerConnection;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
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
 * @SuppressWarnings("PHPMD.TooManyMethods") one test per answer the page can get, and what they build
 * @SuppressWarnings("PHPMD.TooManyPublicMethods") one test per answer the page can get
 * @SuppressWarnings("PHPMD.ExcessiveClassLength") the same tests
 */
#[CoversClass(AcceptInvitation::class)]
#[CoversClass(AcceptInvitationController::class)]
#[CoversClass(RecordRefusedAccountProof::class)]
#[CoversClass(InvitationForExistingAccount::class)]
#[CoversClass(InvitationAccountProofThrottle::class)]
final class AcceptWithAnExistingAccountFunctionalTest extends WebTestCase
{
    use AuthenticatesFunctionalRequests;
    use ResolvesContainerServices;
    use SeatsAnEnabledSecondFactor;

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

    /** An organization decides who works in it and nothing about the account, so it can stop nobody anywhere else. */
    #[Test]
    public function whomOneOrganizationStoppedWorksInTheOneThatInvitesThem(): void
    {
        $this->authenticateAs($this->client, 'administrator@erpify.test', [Role::ADMIN->value], self::ELSEWHERE);
        $this->changeStatusElsewhereTo('DEACTIVATED');
        $this->assertRefused(Response::HTTP_UNPROCESSABLE_ENTITY, 'validation-failed');
        $this->changeStatusElsewhereTo('SUSPENDED');
        $this->assertAnswered(Response::HTTP_OK);
        $this->client->getCookieJar()->clear();

        $this->accept(['currentPassword' => self::PASSWORD]);

        $this->assertAnswered(Response::HTTP_NO_CONTENT);
        $this->client->request(Request::METHOD_GET, '/api/v1/me', server: ['HTTP_ACCEPT' => 'application/json']);
        $this->assertAnswered(Response::HTTP_OK);
        $this->assertSame(
            [self::INVITED_BY => 'ACTIVE ["VIEWER"]', self::ELSEWHERE => 'SUSPENDED ["ADMIN"]'],
            $this->owner->fetchAllKeyValue(
                "SELECT organization_id, concat_ws(' ', status, roles) FROM membership WHERE user_id = ? "
                . 'ORDER BY organization_id',
                [$this->person],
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

    /** Whoever does not remember their password sets another from the link's page, and the link takes that one. */
    #[Test]
    public function aPasswordSetByAResetOpensTheSameLink(): void
    {
        $reset = SingleUseToken::mint($this->service(Clock::class)->now()->add(new DateInterval('PT1H')));
        $resetId = Uuid::generate();
        $this->service(PasswordResetTokenRepository::class)->save(
            PasswordResetToken::issue($resetId, $this->person, $reset->token),
        );
        $this->client->request(
            Request::METHOD_POST,
            '/api/v1/backoffice/reset-password',
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ORIGIN' => 'http://localhost',
                'HTTP_X_CSRF_TOKEN' => 'a-32-char-stateless-csrf-nonce!!',
            ],
            content: \json_encode(
                ['token' => $resetId . '.' . $reset->plaintext(), 'password' => 'set-by-the-reset'],
                JSON_THROW_ON_ERROR,
            ),
        );
        $response = $this->client->getResponse();
        $this->assertSame(Response::HTTP_NO_CONTENT, $response->getStatusCode(), (string) $response->getContent());

        // In the browser that the reset has just signed in.
        $this->send(['currentPassword' => 'set-by-the-reset']);

        $this->assertSame(
            Response::HTTP_NO_CONTENT,
            $this->client->getResponse()->getStatusCode(),
            (string) $this->client->getResponse()->getContent(),
        );
        $this->assertSame('ACCEPTED', $this->owner->fetchOne('SELECT status FROM iam_invitation'));
    }

    /**
     * A budget of this route's own, for the account and whichever link is used. The one its owner proves the password
     * with in every organization has more in it when this ends, and nothing of it is spent.
     */
    #[Test]
    public function theLinkRunsOutOfGuessesAndTheOwnerOfNone(): void
    {
        $before = $this->everythingOfTheAccount();
        $guesses = $this->exhaust($this->service(InvitationAccountProofThrottle::class), $this->person);

        // The pool is reset before every request after the first, so this one is the only one that meets it.
        $this->accept(['currentPassword' => self::PASSWORD]);

        $this->assertRefused(Response::HTTP_TOO_MANY_REQUESTS, 'rate-limited');
        $this->assertSame($before, $this->everythingOfTheAccount());
        $this->assertLessThan(
            $this->exhaust($this->service(CurrentPasswordProofThrottle::class), $this->person),
            $guesses,
            'a link in hand has to be the poorer place to guess',
        );
    }

    #[Test]
    public function guessingThroughALinkSpendsNothingOfTheOwnersBudget(): void
    {
        $whole = $this->exhaust($this->service(CurrentPasswordProofThrottle::class), Uuid::generate());

        $this->accept(['currentPassword' => 'not-the-password']);

        $this->assertRefused(Response::HTTP_FORBIDDEN, 'invalid-current-password');
        $this->assertSame(
            $whole,
            $this->exhaust($this->service(CurrentPasswordProofThrottle::class), $this->person),
        );
    }

    /**
     * A live link is told to wait and a dead one is dead: a page that hears that its link is dead throws it away. To
     * whoever holds only the selector the budget says nothing.
     */
    #[Test]
    #[DataProvider('provideALinkThatRanOutOfAttemptsIsNotCalledDeadCases')]
    public function aLinkThatRanOutOfAttemptsIsNotCalledDead(string $secret, int $status, string $type): void
    {
        $this->exhaustTheLink(\explode('.', $this->token)[0]);
        $this->token .= $secret;

        $this->accept(['password' => 'a-valid-password']);

        $this->assertRefused($status, $type);
        $this->assertSame(
            Response::HTTP_TOO_MANY_REQUESTS === $status,
            $this->client->getResponse()->headers->has('Retry-After'),
        );
    }

    /** @return iterable<string, array{string, int, string}> */
    public static function provideALinkThatRanOutOfAttemptsIsNotCalledDeadCases(): iterable
    {
        yield 'the whole link' => ['', Response::HTTP_TOO_MANY_REQUESTS, 'rate-limited'];
        yield 'the selector and a guess' => ['x', Response::HTTP_BAD_REQUEST, 'invalid-token'];
    }

    /**
     * The browser is signed in as somebody else, of the organization that invites. They are not who guessed, and their
     * organization must not learn from its trail that the address has an account.
     */
    #[Test]
    public function aGuessIsInTheTrailOfTheAccountAndOfNobodySignedInThere(): void
    {
        $this->authenticateAs($this->client, 'bystander@erpify.test', [Role::ADMIN->value], self::INVITED_BY);

        $this->send(['currentPassword' => 'not-the-password']);

        $this->assertRefused(Response::HTTP_FORBIDDEN, 'invalid-current-password');
        $this->assertSame(
            [['anonymous', null, $this->person, self::ELSEWHERE]],
            $this->refusedPasswordsInTheTrail(),
        );
    }

    /** The account changed its address while its password was proven: refused holding the rows, and recorded like any. */
    #[Test]
    public function aRefusalMetUnderTheLocksIsInTheTrailToo(): void
    {
        $proof = AcceptanceProof::ofAccount(function (string $accountId): SecondStep {
            $this->owner->executeStatement(
                "UPDATE identity_user SET email = 'moved@erpify.test' WHERE id = ?",
                [$accountId],
            );

            return SecondStep::accepted($accountId);
        });

        try {
            $this->service(AcceptInvitation::class)->accept($this->token, $proof);
            $this->fail('the account that has the address no more was admitted');
        } catch (InvalidCurrentPassword) {
            // Asserted below: the row stands although the transaction was undone.
        }

        $this->assertSame([['system', null, $this->person, self::ELSEWHERE]], $this->refusedPasswordsInTheTrail());
    }

    /** With no account there is nobody to name, and no organization to tell. */
    #[Test]
    public function aGuessAtNoAccountIsInNobodysTrail(): void
    {
        $this->enterOrganization(self::INVITED_BY);
        $this->token = $this->invite('nobody-has-it@erpify.test');

        $this->accept(['currentPassword' => self::PASSWORD]);

        $this->assertSame([['anonymous', null, null, null]], $this->refusedPasswordsInTheTrail());
    }

    /** @return list<list<mixed>> */
    private function refusedPasswordsInTheTrail(): array
    {
        return $this->owner->fetchAllNumeric(
            'SELECT actor_type, actor_id, resource_id, organization_id FROM audit_log '
            . "WHERE action = 'INVALID_CURRENT_PASSWORD'",
        );
    }

    /** @return int how many attempts it admitted */
    private function exhaust(CurrentPasswordProofThrottle|InvitationAccountProofThrottle $budget, string $of): int
    {
        for ($admitted = 0; $admitted < 1000; ++$admitted) {
            try {
                $budget->ensureWithinBudget($of);
            } catch (RateLimitExceeded) {
                return $admitted;
            }
        }

        $this->fail('the budget has no end');
    }

    private function exhaustTheLink(string $selector): void
    {
        $budget = $this->service(InvitationAcceptThrottle::class);
        $attempts = 0;

        while ($budget->spend($selector)->accepted) {
            $this->assertLessThan(1000, ++$attempts, 'the budget has no end');
        }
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
        $this->send($credentials);
    }

    /**
     * @param array<string, string> $credentials
     */
    private function send(array $credentials): void
    {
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

    private function changeStatusElsewhereTo(string $status): void
    {
        $this->client->request(
            Request::METHOD_PATCH,
            \sprintf('/api/v1/backoffice/users/%s/status', $this->person),
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ORIGIN' => 'http://localhost'],
            content: \json_encode(
                ['status' => $status, 'currentPassword' => 'functional-password'],
                JSON_THROW_ON_ERROR,
            ),
        );
    }

    private function empty(): void
    {
        $this->owner->executeStatement(
            'TRUNCATE iam_invitation, iam_session, membership, organization, identity_user, identity_totp_factor, '
            . 'event_store, audit_log CASCADE',
        );
    }
}
