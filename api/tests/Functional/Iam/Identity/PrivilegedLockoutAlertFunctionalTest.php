<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Identity;

use Closure;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Erpify\Iam\Identity\Application\AlertAdministratorsOfLockouts;
use Erpify\Iam\Identity\Application\LoginAttemptRegistrar;
use Erpify\Iam\Identity\Domain\Entity\User;
use Erpify\Iam\Identity\Domain\HashedPassword;
use Erpify\Iam\Identity\Infrastructure\Messenger\Maintenance\AlertAdministratorsOfLockoutsHandler;
use Erpify\Iam\Identity\Infrastructure\Messenger\Maintenance\AlertAdministratorsOfLockoutsMessage;
use Erpify\Iam\Identity\Infrastructure\Messenger\Maintenance\DeliverOwedAdministratorAlertsHandler;
use Erpify\Iam\Identity\Infrastructure\Messenger\Maintenance\DeliverOwedAdministratorAlertsMessage;
use Erpify\Iam\Identity\Infrastructure\Persistence\Doctrine\DbalUnreportedLockoutDirectory;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Clock\Domain\Clock;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Functional\SeatsAnOrganization;
use Erpify\Tests\Support\Database\OwnerConnection;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Mailer\EventListener\MessageLoggerListener;
use Symfony\Component\Mime\Email;

/**
 * The administrators' lockout alert over the real tick handler, real Postgres and the container's mailer: a failing
 * sign-in that locks an `ADMIN` stamps its own row and mails nothing, and the tick then alerts every other active
 * administrator — one whose own sign-in is locked included — once per lockout, also when the lock was lifted before
 * the tick, and again for a later one once the wait is over — a later lockout tripped in the very second
 * of the reported one included, since each lockout is an ordinal rather than a stored instant; a member's lockout
 * alerts nobody; each delivered alert leaves its row on the trail.
 *
 * Addresses are generated per run and read by containment, so other rows can neither make this pass nor fail it.
 * **The seeds are committed, not rolled back**: the delivery's audit row is written under `IdentityRowLock`, which runs
 * in a transaction of its own and refuses to start inside an open one, so a test wrapped in an outer transaction would
 * watch that refusal being swallowed and the row never written. Every seeded identity, its audit rows and its events
 * are deleted in `tearDown`.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the handler, its directory, the aggregate and the mail capture
 * @SuppressWarnings("PHPMD.ExcessiveClassLength") every outcome of a lockout, over the same committed seeds
 */
#[CoversClass(AlertAdministratorsOfLockoutsHandler::class)]
#[CoversClass(AlertAdministratorsOfLockouts::class)]
#[CoversClass(DbalUnreportedLockoutDirectory::class)]
final class PrivilegedLockoutAlertFunctionalTest extends KernelTestCase
{
    use ResolvesContainerServices;
    use SeatsAnOrganization;

    private const string ALERT_SUBJECT = 'An ERPify administrator account was temporarily locked';

    private EntityManagerInterface $entityManager;

    private Connection $connection;

    /** @var list<string> the identities this test committed, removed in `tearDown` */
    private array $seeded = [];

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();

        $this->entityManager = $this->service(EntityManagerInterface::class);
        $this->connection = $this->entityManager->getConnection();

        // Only the identities this test seeds may be owed an alert, so a lockout another suite left behind is marked
        // reported here rather than mailed to the administrators this test counts.
        $this->connection->executeStatement(
            'UPDATE identity_user SET lockout_reported_seq = lockout_seq '
            . 'WHERE lockout_seq > lockout_reported_seq',
        );
    }

    protected function tearDown(): void
    {
        $subjectColumns = [
            'identity_owed_administrator_alert' => 'user_id',
            'audit_log' => 'resource_id',
            'event_store' => 'aggregate_id',
            'membership' => 'user_id',
            'identity_user' => 'id',
        ];

        foreach ($this->seeded as $id) {
            foreach ($subjectColumns as $table => $column) {
                OwnerConnection::beside($this->connection)->executeStatement(
                    \sprintf('DELETE FROM %s WHERE %s = CAST(:id AS uuid)', $table, $column),
                    ['id' => $id],
                );
            }
        }

        parent::tearDown();
    }

    public function testEveryOtherActiveAdministratorIsAlertedOnceAndTheLockedOneIsNot(): void
    {
        $this->scene(function (): void {
            [$lockedId, $lockedEmail] = $this->seed(Role::ADMIN, $this->lockOut(...));
            [, $otherEmail] = $this->seed(Role::ADMIN);
            [, $alsoLockedEmail] = $this->seed(Role::ADMIN, $this->lockOut(...));
            [, $viewerEmail] = $this->seed(Role::VIEWER);
            $seeded = [$lockedEmail, $otherEmail, $alsoLockedEmail, $viewerEmail];

            $this->assertSame([], $this->alertedAmong($seeded), 'the failing sign-in mailed nothing');
            $this->assertSame(1, $this->ordinal($lockedId, 'lockout_seq'), 'the lock counted on the row');

            $this->tick();
            $this->tick();

            // Two administrators are locked, so each is reported to the other two: the locked recipient included.
            $this->assertSame(
                $this->sorted([$otherEmail, $alsoLockedEmail, $otherEmail, $lockedEmail]),
                $this->sorted($this->alertedAmong($seeded)),
                'each locked administrator is reported to every other active one, once',
            );
            $this->assertInstanceOf(
                DateTimeImmutable::class,
                $this->column($lockedId, 'lockout_alerted_at'),
            );
            $this->assertSame(1, $this->alertRows($lockedId), 'the delivered alert is recorded on the locked identity');
        });
    }

    /**
     * Through the sign-in's own failure path: the tenth wrong password on an administrator locks it and stamps the
     * row inside the request's write, mails nobody, and the next tick alerts.
     */
    public function testTheFailingSignInStampsTheRowAndMailsNothing(): void
    {
        $this->scene(function (): void {
            [$lockedId, $lockedEmail] = $this->seed(Role::ADMIN);
            [, $otherEmail] = $this->seed(Role::ADMIN);
            $registrar = $this->service(LoginAttemptRegistrar::class);

            for ($attempt = 0; $attempt < User::MAX_FAILED_ATTEMPTS; ++$attempt) {
                $registrar->recordFailure($lockedEmail);
            }

            $this->entityManager->clear();

            $this->assertSame([], $this->mailedAmong([$lockedEmail, $otherEmail]), 'the failing sign-in sent mail');
            $this->assertSame(1, $this->ordinal($lockedId, 'lockout_seq'));

            $this->tick();

            $this->assertSame([$otherEmail], $this->alertedAmong([$lockedEmail, $otherEmail]));
        });
    }

    /**
     * The re-lock arm: a lockout behind a decoy is alerted once the hour is over, and its mail says how many there were
     * and when the latest was.
     */
    public function testALockoutBehindADecoyIsAlertedAfterAnHourWithItsCountAndItsInstant(): void
    {
        $this->scene(function (): void {
            [$lockedId, $lockedEmail] = $this->seed(Role::ADMIN, $this->lockOut(...));
            [, $otherEmail] = $this->seed(Role::ADMIN);

            $this->tick();
            $this->connection->executeStatement(
                'UPDATE identity_user SET lockout_seq = lockout_seq + 2, '
                . "last_lockout_at = TIMESTAMP '2041-03-07 10:55:20', "
                . "locked_until = TIMESTAMP '2041-03-07 11:10:20', "
                . "lockout_alerted_at = lockout_alerted_at - interval '59 minutes' "
                . 'WHERE id = CAST(:id AS uuid)',
                ['id' => $lockedId],
            );
            $this->tick();
            $this->assertSame([$otherEmail], $this->alertedAmong([$lockedEmail, $otherEmail]), 'held by the wait');

            $this->connection->executeStatement(
                "UPDATE identity_user SET lockout_alerted_at = lockout_alerted_at - interval '2 minutes' "
                . 'WHERE id = CAST(:id AS uuid)',
                ['id' => $lockedId],
            );
            $this->tick();

            $this->assertSame([$otherEmail, $otherEmail], $this->alertedAmong([$lockedEmail, $otherEmail]));
            $this->assertStringContainsString(
                'stands for 2 lockouts, the latest on 2041-03-07 10:55 UTC.',
                $this->lastAlertText(),
            );
        });
    }

    /**
     * The place in the run is kept with the row: after two alerts the wait is two hours, whatever process asks next.
     */
    public function testTheWaitOfALastingAttackOutlivesTheTick(): void
    {
        $this->scene(function (): void {
            [$lockedId, $lockedEmail] = $this->seed(Role::ADMIN, $this->lockOut(...));
            [, $otherEmail] = $this->seed(Role::ADMIN);

            foreach ([61, 61, 121] as $minutes) {
                $this->tick();
                $this->connection->executeStatement(
                    'UPDATE identity_user SET lockout_seq = lockout_seq + 1, '
                    . "lockout_alerted_at = lockout_alerted_at - make_interval(mins => {$minutes}) "
                    . 'WHERE id = CAST(:id AS uuid)',
                    ['id' => $lockedId],
                );
            }

            $this->assertSame(
                [$otherEmail, $otherEmail],
                $this->alertedAmong([$lockedEmail, $otherEmail]),
                'the second alert waits an hour and the third two',
            );

            $this->tick();

            $this->assertCount(3, $this->alertedAmong([$lockedEmail, $otherEmail]));
            $this->assertSame(3, $this->ordinal($lockedId, 'lockout_alert_run'));
        });
    }

    /**
     * An unlock, a password reset, a redeemed recovery secret or a password change may lift the lock before the tick:
     * the alert is owed by the lockout stamped on the row, not by the lock.
     */
    public function testALockoutLiftedBeforeTheTickIsStillAlerted(): void
    {
        $this->scene(function (): void {
            [, $lockedEmail] = $this->seed(Role::ADMIN, function (User $user): void {
                $this->lockOut($user);
                $user->clearLockout();
            });
            [, $otherEmail] = $this->seed(Role::ADMIN);

            $this->tick();

            $this->assertSame([$otherEmail], $this->alertedAmong([$lockedEmail, $otherEmail]));
        });
    }

    /**
     * Two lockouts in the same stored second are two: the clock is frozen for the whole test, so the lockout tripped
     * after an unlock lands in the second of the one the alert reported, and it is still owed — held by the wait,
     * then alerted once it is over.
     */
    public function testALockoutTrippedInTheReportedOnesStoredSecondIsStillOwed(): void
    {
        $this->scene(function (): void {
            [$lockedId, $lockedEmail] = $this->seed(Role::ADMIN, $this->lockOut(...));
            [, $otherEmail] = $this->seed(Role::ADMIN);

            $now = $this->service(Clock::class)->now();
            $this->tick();
            $this->assertSame(1, $this->ordinal($lockedId, 'lockout_reported_seq'));
            $this->assertSame(
                $now->format('Y-m-d H:i:s'),
                $this->column($lockedId, 'lockout_alerted_at')?->format('Y-m-d H:i:s'),
            );

            $user = $this->entityManager->find(User::class, $lockedId);
            $this->assertInstanceOf(User::class, $user);
            $user->clearLockout();
            $this->lockOut($user);
            $user->pullDomainEvents();
            $this->entityManager->flush();
            $this->entityManager->clear();

            $this->assertSame(2, $this->ordinal($lockedId, 'lockout_seq'), 'the relock was not counted');
            $this->assertSame(
                $now->format('U.u'),
                $this->service(Clock::class)->now()->format('U.u'),
                'both lockouts were tripped at one instant',
            );

            $this->tick();
            $this->assertSame([$otherEmail], $this->alertedAmong([$lockedEmail, $otherEmail]), 'held by the wait');

            $this->connection->executeStatement(
                'UPDATE identity_user '
                . "SET lockout_alerted_at = lockout_alerted_at - interval '2 days' "
                . 'WHERE id = CAST(:id AS uuid)',
                ['id' => $lockedId],
            );
            $this->tick();

            $this->assertSame([$otherEmail, $otherEmail], $this->alertedAmong([$lockedEmail, $otherEmail]));
            $this->assertSame(2, $this->ordinal($lockedId, 'lockout_reported_seq'));
        });
    }

    public function testAMembersLockoutAlertsNobody(): void
    {
        $this->scene(function (): void {
            [$memberId, $memberEmail] = $this->seed(Role::MANAGER, $this->lockOut(...));
            [, $adminEmail] = $this->seed(Role::ADMIN);

            $this->tick();

            $this->assertSame([], $this->alertedAmong([$memberEmail, $adminEmail]));
            $this->assertSame(1, $this->ordinal($memberId, 'lockout_reported_seq'), 'the lockout is settled');
            $this->assertSame(0, $this->alertRows($memberId));
        });
    }

    /** One lock, and each organization where they administer hears of it once and in its own trail. */
    #[TestWith([Role::ADMIN, 2])]
    #[TestWith([Role::VIEWER, 1])]
    public function testThePersonOfTwoOrganizationsIsReportedWhereTheyAdminister(Role $elsewhere, int $told): void
    {
        $this->scene(function () use ($elsewhere, $told): void {
            [$lockedId, $lockedEmail] = $this->seed(Role::ADMIN, $this->lockOut(...));
            $this->seatMember($lockedId, FixedTenantContext::OTHER_ORGANIZATION_ID, [$elsewhere->value]);
            [, $here] = $this->seed(Role::ADMIN);
            [, $there] = $this->seed(Role::ADMIN, organizationId: FixedTenantContext::OTHER_ORGANIZATION_ID);

            $this->tick();
            $this->tick();

            $this->assertSame(
                $this->sorted(\array_slice([$here, $there], 0, $told)),
                $this->sorted($this->alertedAmong([$lockedEmail, $here, $there])),
            );
            $this->assertSame(
                \array_slice([
                    FixedTenantContext::ORGANIZATION_ID,
                    FixedTenantContext::OTHER_ORGANIZATION_ID,
                ], 0, $told),
                OwnerConnection::beside($this->connection)->fetchFirstColumn(
                    "SELECT organization_id FROM audit_log WHERE action = 'ACCOUNT_LOCKOUT_ADMINISTRATORS_ALERTED' "
                    . 'AND resource_id = CAST(? AS uuid) ORDER BY organization_id',
                    [$lockedId],
                ),
            );
        });
    }

    private function tick(): void
    {
        $this->service(AlertAdministratorsOfLockoutsHandler::class)(new AlertAdministratorsOfLockoutsMessage());
        $this->entityManager->clear();
        $this->service(DeliverOwedAdministratorAlertsHandler::class)(new DeliverOwedAdministratorAlertsMessage());
        $this->entityManager->clear();
    }

    private function lockOut(User $user): void
    {
        $now = $this->service(Clock::class)->now();

        for ($attempt = 0; $attempt < User::MAX_FAILED_ATTEMPTS; ++$attempt) {
            $user->recordFailedAttempt($now);
        }

        $this->assertTrue($user->isLockedAt($now));
    }

    /**
     * @param (Closure(User): void)|null $shape
     *
     * @return array{string, string} the identity's id and address
     */
    private function seed(
        Role $role,
        ?Closure $shape = null,
        string $organizationId = FixedTenantContext::ORGANIZATION_ID,
    ): array {
        $id = Uuid::generate();
        $email = \sprintf('lockout-alert-%s@erpify.test', \str_replace('-', '', $id));
        $user = User::register($id, $email, HashedPassword::fromHash('hashed-' . $id));

        if ($shape instanceof Closure) {
            $shape($user);
        }

        $user->pullDomainEvents();
        $this->entityManager->persist($user);
        $this->entityManager->flush();
        $this->entityManager->clear();
        $this->seatMember($id, $organizationId, [$role->value]);
        $this->seeded[] = $id;

        return [$id, $email];
    }

    /**
     * @param list<string> $among
     *
     * @return list<string> the addresses among `$among` the alert reached, once per mail
     */
    private function alertedAmong(array $among): array
    {
        return $this->mailedAmong($among, self::ALERT_SUBJECT);
    }

    /**
     * @param list<string> $among
     *
     * @return list<string> the addresses among `$among` any mail — or one titled `$subject` — reached, once per mail
     */
    private function mailedAmong(array $among, ?string $subject = null): array
    {
        $recipients = [];

        foreach ($this->mails($subject) as $message) {
            foreach ($message->getTo() as $address) {
                if (\in_array($address->getAddress(), $among, true)) {
                    $recipients[] = $address->getAddress();
                }
            }
        }

        return $recipients;
    }

    private function lastAlertText(): string
    {
        $body = \array_last($this->mails(self::ALERT_SUBJECT))?->getTextBody();

        return \is_string($body) ? \preg_replace('/\s+/', ' ', $body) ?? '' : '';
    }

    /**
     * @return list<Email> every mail sent, or those titled `$subject`, in order
     */
    private function mails(?string $subject): array
    {
        $logger = self::getContainer()->get('mailer.message_logger_listener');
        $this->assertInstanceOf(MessageLoggerListener::class, $logger);

        return \array_values(\array_filter(
            $logger->getEvents()->getMessages(),
            static fn (object $message): bool => $message instanceof Email
                && (null === $subject || $subject === $message->getSubject()),
        ));
    }

    /**
     * @param list<string> $addresses
     *
     * @return list<string>
     */
    private function sorted(array $addresses): array
    {
        \sort($addresses);

        return $addresses;
    }

    private function alertRows(string $userId): int
    {
        $count = OwnerConnection::beside($this->connection)->fetchOne(
            "SELECT count(*) FROM audit_log WHERE action = 'ACCOUNT_LOCKOUT_ADMINISTRATORS_ALERTED' "
            . 'AND resource_id = CAST(:id AS uuid)',
            ['id' => $userId],
        );
        $this->assertIsNumeric($count);

        return (int) $count;
    }

    private function ordinal(string $id, string $column): int
    {
        $value = $this->connection->fetchOne(
            \sprintf('SELECT %s FROM identity_user WHERE id = CAST(:id AS uuid)', $column),
            ['id' => $id],
        );
        $this->assertIsNumeric($value);

        return (int) $value;
    }

    private function column(string $id, string $column): ?DateTimeImmutable
    {
        $value = $this->connection->fetchOne(
            \sprintf('SELECT %s FROM identity_user WHERE id = CAST(:id AS uuid)', $column),
            ['id' => $id],
        );

        return \is_string($value) ? new DateTimeImmutable($value) : null;
    }

    /**
     * Runs a scene over committed seeds, clearing the entity manager afterwards so the next read is the database's.
     *
     * @param Closure(): void $testBody
     */
    private function scene(Closure $testBody): void
    {
        try {
            $testBody();
        } finally {
            $this->entityManager->clear();
        }
    }
}
