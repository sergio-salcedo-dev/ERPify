<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Identity;

use Closure;
use Doctrine\DBAL\Connection;
use Erpify\Iam\Identity\Application\ChangeUserRoles;
use Erpify\Iam\Identity\Application\FulfilIdentityErasure;
use Erpify\Iam\Identity\Application\RemoveFromOrganization;
use Erpify\Iam\Identity\Domain\Repository\UserRepository;
use Erpify\Iam\Session\Application\SessionSubjectLock;
use Erpify\Iam\Session\Application\StartSession;
use Erpify\Iam\Session\Domain\Entity\Session;
use Erpify\Iam\Session\Domain\Repository\SessionRepository;
use Erpify\Organization\Membership\Application\GrantMembership;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Clock\Domain\Clock;
use Erpify\Shared\Event\Domain\EventBus;
use Erpify\Shared\Persistence\Application\TransactionManager;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Functional\Iam\RunsARivalProcess;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Functional\SeatsAnOrganization;
use Erpify\Tests\Support\Database\OwnerConnection;
use Erpify\Tests\Unit\Iam\Session\Application\RecordingCurrentSessionReference;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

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

        $session = Uuid::generate();
        $this->service(SessionRepository::class)->save(Session::start(
            $session,
            $this->person,
            $alsoInTheSecond ? self::SECOND : self::FIRST,
            'A browser',
            null,
            $this->service(Clock::class)->now()->modify('+1 day'),
        ));
        $this->enterOrganization();

        $rival = $this->service(TransactionManager::class)->transactional(
            function () use ($first, $second, $organizationId, $session): \Symfony\Component\Process\Process {
                $first($this);
                $rival = $this->rival(
                    $second,
                    $organizationId,
                    'switch' === $second ? $session : $this->person,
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
        $removal = static fn (self $test) => $test->service(RemoveFromOrganization::class)->run($test->person);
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

    /** Accepting an invitation holds it before the person, so the other way round the two would wait for each other. */
    #[Test]
    public function theInvitationIsHeldBeforeThePerson(): void
    {
        $this->seatMember($this->person, self::SECOND, [Role::VIEWER->value]);
        $this->plantInvitation($this->person, self::FIRST);
        $this->enterOrganization();
        $this->connection->beginTransaction();
        $this->connection->executeStatement(
            'SELECT id FROM iam_invitation WHERE invited_user_id = ? FOR UPDATE',
            [$this->person],
        );

        $rival = $this->rival('remove', self::FIRST, $this->person, $this->administrator);
        $this->untilItWaitsFor($this->connection, $rival);
        $held = $this->connection->fetchFirstColumn(
            'SELECT id FROM identity_user WHERE id = ? FOR UPDATE SKIP LOCKED',
            [$this->person],
        );
        $this->connection->commit();

        $this->assertSame([$this->person], $held);
        $this->assertSame('done', $this->outcomeOf($rival));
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
        ))->start($this->person, self::FIRST, 'A browser', null, false);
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
