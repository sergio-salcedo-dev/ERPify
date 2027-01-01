<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Identity;

use Closure;
use Doctrine\DBAL\Connection;
use Erpify\Iam\Identity\Application\AdministrationLock;
use Erpify\Iam\Identity\Application\ChangeUserRoles;
use Erpify\Iam\Identity\Application\FulfilIdentityErasure;
use Erpify\Iam\Identity\Application\IdentityAddressLock;
use Erpify\Iam\Identity\Application\RemoveFromOrganization;
use Erpify\Iam\Identity\Application\ResweepErasedSubjects;
use Erpify\Iam\Identity\Application\ReturnedSubjects;
use Erpify\Iam\Identity\Application\SwitchOrganization;
use Erpify\Iam\Identity\Domain\Email;
use Erpify\Iam\Identity\Domain\Repository\UserRepository;
use Erpify\Iam\Invitation\Application\AcceptInvitation;
use Erpify\Iam\Session\Application\SessionSubjectLock;
use Erpify\Iam\Session\Application\StartSession;
use Erpify\Iam\Session\Domain\Entity\Session;
use Erpify\Iam\Session\Domain\Repository\SessionRepository;
use Erpify\Iam\Session\Domain\SessionId;
use Erpify\Organization\Membership\Application\GrantMembership;
use Erpify\Organization\Membership\Application\HeldMembership;
use Erpify\Organization\Membership\Application\PersonMemberships;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Clock\Domain\Clock;
use Erpify\Shared\Event\Domain\EventBus;
use Erpify\Shared\Persistence\Application\TransactionManager;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Functional\Iam\RunsARivalProcess;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Functional\SeatsAnOrganization;
use Erpify\Tests\Support\AccountProof;
use Erpify\Tests\Support\Database\OwnerConnection;
use Erpify\Tests\Unit\Iam\Session\Application\RecordingCurrentSessionReference;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Process\Process;

/**
 * A removal and another act on the same person at the same time, each in both orders. Whichever comes second waits for
 * the first and is judged by what it left, so nobody ends up with an account no organization has, a session where they
 * are no member or a membership of an account that is gone.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 * @SuppressWarnings("PHPMD.UnusedPrivateMethod") called by the closures of the data providers
 */
#[CoversClass(RemoveFromOrganization::class)]
#[CoversClass(ReturnedSubjects::class)]
#[CoversClass(ResweepErasedSubjects::class)]
final class RemovalRacesFunctionalTest extends KernelTestCase
{
    use PlantsRowsNamingAPerson;
    use ResolvesContainerServices;
    use RunsARivalProcess;
    use SeatsAnOrganization;

    private const string FIRST = FixedTenantContext::ORGANIZATION_ID;

    private const string SECOND = FixedTenantContext::OTHER_ORGANIZATION_ID;

    private Connection $connection;

    private string $person;

    private string $administrator;

    private string $session = '';

    /** Of the invitation another organization has waiting for the person, while they are not of it. */
    private string $token = '';

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = $this->service(Connection::class);
        $this->emptyPeople();

        $this->administrator = Uuid::generate();
        $this->plantAccount($this->administrator);
        $this->seatMember($this->administrator, self::FIRST, [Role::ADMIN->value]);

        $this->person = Uuid::generate();
        $this->plantAccount($this->person);
        $this->seatMember($this->person, self::FIRST, [Role::VIEWER->value]);
        $this->seatOrganization(self::SECOND);
    }

    protected function tearDown(): void
    {
        $this->emptyPeople();
        parent::tearDown();
    }

    /**
     * @param Closure(self): void                     $first
     * @param array{bool, list<string>, list<string>} $left  whether the account is, and where they belong and may work
     */
    #[Test]
    #[DataProvider('provideTheSecondIsJudgedByWhatTheFirstLeftCases')]
    public function theSecondIsJudgedByWhatTheFirstLeft(
        bool $alsoInTheSecond,
        Closure $first,
        string $second,
        string $organizationId,
        string $outcome,
        array $left,
    ): void {
        if ($alsoInTheSecond) {
            $this->seatMember($this->person, self::SECOND, [Role::VIEWER->value]);
        }

        if (!$alsoInTheSecond) {
            $this->token = $this->plantPendingInvitation($this->addressOf($this->person), self::SECOND);
        }

        $this->session = Uuid::generate();
        $this->service(SessionRepository::class)->save(Session::start(
            $this->session,
            $this->person,
            $alsoInTheSecond ? self::SECOND : self::FIRST,
            'A browser',
            null,
            $this->service(Clock::class)->now()->modify('+1 day'),
        ));
        $this->enterOrganization();

        $rival = $this->service(TransactionManager::class)->transactional(
            function () use ($first, $second, $organizationId): Process {
                $first($this);
                $rival = $this->rival(
                    $second,
                    $organizationId,
                    match ($second) {
                        'switch' => $this->session,
                        'accept-with-the-account' => $this->token,
                        'invite-administrator' => $this->addressOf($this->person),
                        default => $this->person,
                    },
                    'remove' === $second && self::FIRST === $organizationId ? $this->administrator : null,
                );
                $this->untilItWaitsFor($this->connection, $rival);

                return $rival;
            },
        );

        $this->assertSame($outcome, $this->outcomeOf($rival));
        $this->assertSame($left, $this->whatIsLeft());
    }

    /**
     * @return iterable<string, array{
     *     bool,
     *     Closure(self): void,
     *     string,
     *     string,
     *     string,
     *     array{bool, list<string>, list<string>},
     * }>
     */
    public static function provideTheSecondIsJudgedByWhatTheFirstLeftCases(): iterable
    {
        $removal = static function (self $test): void {
            $test->service(RemoveFromOrganization::class)->run($test->person);
        };
        $theirs = self::SECOND;
        $gone = [false, [], []];

        yield 'two removals from the only organization' => [
            false, $removal, 'remove', self::FIRST, 'user-not-found', $gone,
        ];
        yield 'two removals from one of two' => [
            true, $removal, 'remove', self::FIRST, 'user-not-found', [true, [$theirs], [$theirs]],
        ];
        yield 'a removal from each of the two: the second one ends the account' => [
            true, $removal, 'remove', self::SECOND, 'done', $gone,
        ];
        yield 'a removal behind the grant that keeps the account' => [
            false, static fn (self $test) => $test->joinTheSecond(), 'remove', self::FIRST, 'done',
            [true, [$theirs], []],
        ];
        yield 'a grant behind the removal that ended the account' => [
            false, $removal, 'join', self::SECOND, 'user-not-found', $gone,
        ];
        yield 'a removal behind their acceptance elsewhere, which keeps the account' => [
            false, static fn (self $test) => $test->acceptElsewhere(), 'remove', self::FIRST, 'done',
            [true, [$theirs], []],
        ];
        yield 'their acceptance elsewhere behind the removal that ended the account' => [
            false, $removal, 'accept-with-the-account', self::SECOND, 'invalid-current-password', $gone,
        ];
        yield 'an invitation back as administrator behind the removal' => [
            true, $removal, 'invite-administrator', self::FIRST, 'done', [true, [$theirs], [$theirs]],
        ];
        yield 'a removal behind a sign-in here' => [
            true, static fn (self $test) => $test->signInHere(), 'remove', self::FIRST, 'done',
            [true, [$theirs], [$theirs]],
        ];
        yield 'a sign-in here behind the removal' => [
            true, $removal, 'sign-in', self::FIRST, 'unauthenticated', [true, [$theirs], [$theirs]],
        ];
        yield 'a switch to here behind the removal' => [
            true, $removal, 'switch', self::FIRST, 'membership-not-found', [true, [$theirs], [$theirs]],
        ];
        yield 'a removal behind a switch to here' => [
            true, static fn (self $test) => $test->switchToTheFirst(), 'remove', self::FIRST, 'done',
            [true, [$theirs], []],
        ];
        yield 'a removal behind the end of the account' => [
            false,
            static function (self $test): void {
                $test->service(FulfilIdentityErasure::class)->execute($test->person);
            },
            'remove', self::FIRST, 'user-not-found', $gone,
        ];
        yield 'an end of the account behind the removal' => [
            false, $removal, 'erase', self::FIRST, 'done', $gone,
        ];
        yield 'a removal behind the promotion to administrator' => [
            false,
            static fn (self $test) => $test->service(ChangeUserRoles::class)->run($test->person, Role::ADMIN),
            'remove', self::FIRST, 'administrator-removal-requires-demotion', [true, [self::FIRST], []],
        ];
        yield 'a promotion behind the removal' => [
            true, $removal, 'promote', self::FIRST, 'not-a-member', [true, [$theirs], [$theirs]],
        ];
    }

    /**
     * Inviting an administrator holds the address and then the organization, so the other way round the two would wait
     * for each other. Waiting for the address, a removal holds neither of the rows that come after.
     */
    #[Test]
    public function theAddressIsHeldBeforeTheOrganizationAndThePerson(): void
    {
        $this->enterOrganization();
        $this->connection->beginTransaction();
        $this->service(IdentityAddressLock::class)->hold(Email::from($this->addressOf($this->person)));

        $rival = $this->rival('remove', self::FIRST, $this->person, $this->administrator);
        $this->untilItWaitsFor($this->connection, $rival);
        $this->connection->executeStatement("SET LOCAL lock_timeout = '2s'");
        $this->service(AdministrationLock::class)->take();
        $held = $this->connection->fetchFirstColumn(
            'SELECT id FROM identity_user WHERE id = ? FOR UPDATE SKIP LOCKED',
            [$this->person],
        );
        $this->connection->commit();

        $this->assertSame([$this->person], $held);
        $this->assertSame('done', $this->outcomeOf($rival));
    }

    /** The sweep of the organization they left reads that they are not back, and waits to act on it. */
    #[Test]
    public function whoIsAdmittedBackWhileTheirRowsAreSweptKeepsThem(): void
    {
        $this->seatMember($this->person, self::SECOND, [Role::VIEWER->value]);
        $this->enterOrganization();
        $this->service(RemoveFromOrganization::class)->run($this->person);
        $this->plantAuditRow($this->person, self::FIRST);

        $rival = $this->service(TransactionManager::class)->transactional(function (): Process {
            $this->service(UserRepository::class)->findByIdForUpdate($this->person);
            $this->service(GrantMembership::class)->grantIn(self::FIRST, $this->person, Role::VIEWER);
            $rival = $this->rival('resweep', self::FIRST, $this->person);
            $this->untilItWaitsFor($this->connection, $rival);

            return $rival;
        });

        $this->assertSame('done', $this->outcomeOf($rival));
        $this->assertContains('audit_log', $this->tablesNaming($this->person, self::FIRST));
        $this->assertSame(0, $this->owner()->fetchOne('SELECT COUNT(*) FROM identity_erasure_resweep'));
    }

    private function switchToTheFirst(): void
    {
        $request = new Request();
        $request->setSession(new HttpSession(new MockArraySessionStorage()));
        $this->service(RequestStack::class)->push($request);
        $here = \array_find(
            $this->service(PersonMemberships::class)->of($this->person),
            static fn (HeldMembership $held): bool => $held->isOf(self::FIRST),
        );
        $this->assertInstanceOf(HeldMembership::class, $here);

        $this->service(SwitchOrganization::class)
            ->to($here->id, SessionId::fromString($this->session), $this->person, self::SECOND)
        ;
    }

    private function acceptElsewhere(): void
    {
        $this->service(AcceptInvitation::class)
            ->accept($this->token, AccountProof::given($this->service(UserRepository::class)))
        ;
    }

    private function joinTheSecond(): void
    {
        $this->service(UserRepository::class)->findByIdForUpdate($this->person);
        $this->service(GrantMembership::class)->grantIn(self::SECOND, $this->person, Role::VIEWER);
    }

    private function signInHere(): void
    {
        (new StartSession(
            $this->service(SessionRepository::class),
            new RecordingCurrentSessionReference(),
            $this->service(EventBus::class),
            $this->service(TransactionManager::class),
            $this->service(Clock::class),
            $this->service(SessionSubjectLock::class),
        ))->start(
            $this->person,
            self::FIRST,
            $this->service(UserRepository::class)->findById($this->person)?->passwordHash()?->toString(),
            'A browser',
            null,
            false,
        );
    }

    /**
     * @return array{bool, list<mixed>, list<mixed>}
     */
    private function whatIsLeft(): array
    {
        $of = [$this->person];

        return [
            1 === $this->owner()->fetchOne('SELECT COUNT(*) FROM identity_user WHERE id = ?', $of),
            $this->owner()->fetchFirstColumn('SELECT organization_id FROM membership WHERE user_id = ?', $of),
            $this->owner()->fetchFirstColumn(
                "SELECT organization_id FROM iam_session WHERE status = 'ACTIVE' AND user_id = ?",
                $of,
            ),
        ];
    }

    private function owner(): Connection
    {
        return OwnerConnection::beside($this->connection);
    }
}
