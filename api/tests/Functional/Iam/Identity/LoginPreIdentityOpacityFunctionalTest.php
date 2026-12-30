<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Identity;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Erpify\Iam\Identity\Domain\Entity\User;
use Erpify\Iam\Identity\Domain\HashedPassword;
use Erpify\Iam\Identity\Domain\Repository\UserRepository;
use Erpify\Iam\Identity\Infrastructure\Security\LockedIdentityLoginRefusalListener;
use Erpify\Iam\Identity\Infrastructure\Security\PasswordHasher;
use Erpify\Iam\Identity\Infrastructure\Security\ProblemDetailsAuthenticationFailureHandler;
use Erpify\Iam\Identity\Infrastructure\Security\SuspendedMemberLoginRefusalListener;
use Erpify\Iam\Identity\Infrastructure\Security\UniformLoginFailureListener;
use Erpify\Iam\Identity\Infrastructure\Security\UserChecker;
use Erpify\Iam\Identity\Infrastructure\Security\UserProvider;
use Erpify\Shared\Clock\Domain\SystemClock;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Functional\ComparesOpaqueRefusals;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Functional\SeatsAnOrganization;
use Erpify\Tests\Support\Database\OwnerConnection;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\UserMother;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The pre-identity login failures — a wrong password, an email no identity carries, an `INVITED` identity that never
 * set a credential, and the CORRECT password of a `SUSPENDED` person, of one no organization has, of an identity out of
 * service or of a locked one — must be ONE answer on the wire, because the whole point of the uniform 401 is that a
 * caller cannot tell which of them happened. The last four are why the walls run before verification: answered apart,
 * the right password is the one response that differs, and those identities count no failed attempt to bound the
 * guessing.
 *
 * Each of them is already asserted apart, on the members someone thought to name (`status`, `type`,
 * `title`). Nothing compared the three answers to EACH OTHER, so a member outside that list — a `detail`, an
 * extension, a differing header, a reordered payload — could diverge with every one of those assertions still
 * green. This drives all of them through the real firewall against real Postgres and compares the whole BODY
 * plus `Content-Type` as one value, which is narrower than "whole responses" and the difference is worth
 * naming: every other response header is outside the comparison. That is not hypothetical here — merely
 * touching the session adds `Set-Cookie`, `Cache-Control` and `Expires`, as `SessionAdmissionGate::refuse()`
 * records, so a failure path that came to touch the session while its siblings did not would be a
 * pre-identity oracle this test stays green over. Widening it means naming a free list (`Date`, the
 * profiler headers, the correlation id), which is a decision rather than an omission.
 *
 * Three members are set aside, and only three. `instance` and `correlation-id` are minted per occurrence and
 * per request, so both MUST differ (that they differ is asserted). The `debug` extension exists to name the
 * cause and is emitted under `dev`/`test` only — `prod` omits it entirely — so comparing it would assert the
 * opposite of its own contract; every other member, and the order they are spelled in, is compared as a
 * whole.
 *
 * One identity per case of setup against the real graph is inherent to driving the firewall end to end.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
#[CoversClass(LockedIdentityLoginRefusalListener::class)]
#[CoversClass(SuspendedMemberLoginRefusalListener::class)]
#[CoversClass(ProblemDetailsAuthenticationFailureHandler::class)]
#[CoversClass(UniformLoginFailureListener::class)]
#[CoversClass(UserChecker::class)]
#[CoversClass(UserProvider::class)]
final class LoginPreIdentityOpacityFunctionalTest extends WebTestCase
{
    use ComparesOpaqueRefusals;
    use ResolvesContainerServices;
    use SeatsAnOrganization;

    private const string LOGIN_PATH = '/api/v1/backoffice/login';

    private const string ORIGIN = 'http://localhost';

    private const string REGISTERED_PASSWORD = 'the-registered-password';

    private const string WRONG_PASSWORD = 'not-the-registered-password';

    private const string WRONG_PASSWORD_CASE = 'a wrong password on a registered identity';

    private const string UNKNOWN_EMAIL_CASE = 'an email no identity carries';

    private const string INVITED_CASE = 'an INVITED identity that never set a credential';

    private const string SUSPENDED_CASE = 'the correct password of somebody their organization suspended';

    private const string NOT_IN_SERVICE_CASE = 'the correct password of an identity out of service';

    private const string NOWHERE_CASE = 'the correct password of somebody no organization has';

    private const string NOWHERE_WRONG_CASE = 'a wrong password of somebody no organization has';

    private const string LOCKED_CASE = 'the correct password of a locked identity';

    private KernelBrowser $client;

    private Connection $connection;

    /** @var list<string> ids of the identities this test seeded, so teardown removes those rows and no others */
    private array $seededUserIds = [];

    private string $activeEmail = '';

    private string $invitedEmail = '';

    private string $suspendedEmail = '';

    private string $notInServiceEmail = '';

    private string $nowhereEmail = '';

    private string $lockedEmail = '';

    #[Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        // Persistent kernel so the cached connection and container stay valid across every request one test
        // makes; the cookie jar is cleared per request so each login is a clean anonymous call.
        $this->client->disableReboot();

        $this->connection = $this->service(EntityManagerInterface::class)->getConnection();

        $activeId = Uuid::generate();
        $invitedId = Uuid::generate();
        // UUIDv7 shares a timestamp prefix between close-in-time mints, so the whole id (dashes stripped) is
        // the only collision-free local part — and the rows of a concurrent run must not be reachable here.
        $this->activeEmail = \sprintf('opacity-active-%s@erpify.test', \str_replace('-', '', $activeId));
        $this->invitedEmail = \sprintf('opacity-invited-%s@erpify.test', \str_replace('-', '', $invitedId));

        $hash = $this->service(PasswordHasher::class)->hash(self::REGISTERED_PASSWORD);
        $users = $this->service(UserRepository::class);
        $users->save(User::register($activeId, $this->activeEmail, HashedPassword::fromHash($hash)));
        $users->save(UserMother::invited($invitedId, $this->invitedEmail));

        $suspendedId = Uuid::generate();
        $this->suspendedEmail = \sprintf('opacity-suspended-%s@erpify.test', \str_replace('-', '', $suspendedId));
        $suspended = User::register($suspendedId, $this->suspendedEmail, HashedPassword::fromHash($hash));
        $users->save($suspended);
        $this->seatMember($suspendedId, status: 'SUSPENDED');

        $notInServiceId = Uuid::generate();
        $this->notInServiceEmail = \sprintf(
            'opacity-not-in-service-%s@erpify.test',
            \str_replace('-', '', $notInServiceId),
        );
        $notInService = User::register(
            $notInServiceId,
            $this->notInServiceEmail,
            HashedPassword::fromHash($hash),
        );
        UserMother::putOutOfService($notInService);

        $users->save($notInService);

        $lockedId = Uuid::generate();
        $this->lockedEmail = \sprintf('opacity-locked-%s@erpify.test', \str_replace('-', '', $lockedId));
        $locked = User::register($lockedId, $this->lockedEmail, HashedPassword::fromHash($hash));

        for ($attempt = 0; $attempt < User::MAX_FAILED_ATTEMPTS; ++$attempt) {
            $locked->recordFailedAttempt(SystemClock::now());
        }

        $users->save($locked);

        $nowhereId = Uuid::generate();
        $this->nowhereEmail = \sprintf('opacity-nowhere-%s@erpify.test', \str_replace('-', '', $nowhereId));
        $users->save(User::register($nowhereId, $this->nowhereEmail, HashedPassword::fromHash($hash)));

        $this->seededUserIds = [$activeId, $invitedId, $suspendedId, $notInServiceId, $lockedId, $nowhereId];
    }

    protected function tearDown(): void
    {
        // Scoped to the rows this test minted rather than a truncate: the suite runs against a shared
        // database, so removing anything else would be destroying another test's fixture.
        foreach ($this->seededUserIds as $seededUserId) {
            OwnerConnection::beside($this->connection)
                ->executeStatement('DELETE FROM membership WHERE user_id = ?', [$seededUserId])
            ;
            $this->connection->executeStatement('DELETE FROM identity_user WHERE id = ?', [$seededUserId]);
        }

        parent::tearDown();
    }

    public function testEveryPreIdentityFailureAnswersOneIndistinguishableResponse(): void
    {
        $answers = [];
        $perOccurrence = [];

        foreach ($this->preIdentityFailures() as $case => [$email, $password]) {
            $this->post($email, $password);

            $response = $this->client->getResponse();
            $raw = (string) $response->getContent();

            $this->assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode(), $case . ': ' . $raw);

            [$body, $members] = $this->comparableRefusal($raw, $case);
            $perOccurrence[] = $members;

            $answers[$case] = [
                'content-type' => $response->headers->get('Content-Type'),
                'headers' => \array_keys($response->headers->all()),
                'cookies' => $response->headers->getCookies(),
                'body' => $body,
            ];
        }

        // Every case answered, asserted before the comparison: an empty or short map would otherwise
        // make the identity assertions below compare a value against itself, or against nothing.
        $this->assertArrayHasKey(self::WRONG_PASSWORD_CASE, $answers);
        $this->assertArrayHasKey(self::UNKNOWN_EMAIL_CASE, $answers);
        $this->assertArrayHasKey(self::INVITED_CASE, $answers);
        $this->assertArrayHasKey(self::SUSPENDED_CASE, $answers);
        $this->assertArrayHasKey(self::NOT_IN_SERVICE_CASE, $answers);
        $this->assertArrayHasKey(self::LOCKED_CASE, $answers);
        $this->assertArrayHasKey(self::NOWHERE_CASE, $answers);
        $this->assertArrayHasKey(self::NOWHERE_WRONG_CASE, $answers);

        $reference = $answers[self::WRONG_PASSWORD_CASE];

        $this->assertStringContainsString('application/problem+json', (string) $reference['content-type']);

        $this->assertRefusalsAreIndistinguishable($answers, $perOccurrence);
    }

    /**
     * @return iterable<string, array{0: string, 1: string}> the submitted email and password, per case
     */
    private function preIdentityFailures(): iterable
    {
        yield self::WRONG_PASSWORD_CASE => [$this->activeEmail, self::WRONG_PASSWORD];
        yield self::UNKNOWN_EMAIL_CASE => ['nobody-' . Uuid::generate() . '@erpify.test', self::WRONG_PASSWORD];
        yield self::INVITED_CASE => [$this->invitedEmail, self::REGISTERED_PASSWORD];
        yield self::SUSPENDED_CASE => [$this->suspendedEmail, self::REGISTERED_PASSWORD];
        yield self::NOT_IN_SERVICE_CASE => [$this->notInServiceEmail, self::REGISTERED_PASSWORD];
        yield self::LOCKED_CASE => [$this->lockedEmail, self::REGISTERED_PASSWORD];
        yield self::NOWHERE_CASE => [$this->nowhereEmail, self::REGISTERED_PASSWORD];
        yield self::NOWHERE_WRONG_CASE => [$this->nowhereEmail, self::WRONG_PASSWORD];
    }

    private function post(string $email, string $password): void
    {
        $this->client->getCookieJar()->clear();
        $this->client->request(
            Request::METHOD_POST,
            self::LOGIN_PATH,
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_ORIGIN' => self::ORIGIN,
            ],
            content: (string) \json_encode(['email' => $email, 'password' => $password]),
        );
    }
}
