<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Identity;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Erpify\Iam\Identity\Application\DeliverOwedAdministratorAlerts;
use Erpify\Iam\Identity\Application\EraseIdentitySubject;
use Erpify\Iam\Identity\Application\LockedFactorConfirmation;
use Erpify\Iam\Identity\Application\ResetSecondFactor;
use Erpify\Iam\Identity\Application\SecondStepVerdict;
use Erpify\Iam\Identity\Application\TotpSecretVault;
use Erpify\Iam\Identity\Application\VerifySecondStep;
use Erpify\Iam\Identity\Domain\Entity\OwedAdministratorAlert;
use Erpify\Iam\Identity\Domain\Entity\TotpFactor;
use Erpify\Iam\Identity\Domain\Entity\User;
use Erpify\Iam\Identity\Domain\Enum\AdministratorAlertKind;
use Erpify\Iam\Identity\Domain\Exception\LockedFactorResetUnconfirmed;
use Erpify\Iam\Identity\Domain\HashedPassword;
use Erpify\Iam\Identity\Domain\OwedLockouts;
use Erpify\Iam\Identity\Domain\Repository\OwedAdministratorAlertRepository;
use Erpify\Iam\Identity\Infrastructure\Messenger\Maintenance\DeliverOwedAdministratorAlertsHandler;
use Erpify\Iam\Identity\Infrastructure\Messenger\Maintenance\DeliverOwedAdministratorAlertsMessage;
use Erpify\Iam\Identity\Infrastructure\Persistence\Doctrine\DoctrineOwedAdministratorAlertRepository;
use Erpify\Shared\Access\Domain\Role;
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
 * The administrators' owed alerts over the real use cases, the real tick handler and Postgres: the refusal that locks a
 * second step writes its row in its own unit; a reset of an administrator's factor writes another in its transaction
 * and a refused reset writes none; deleting the factor leaves both owed; the tick delivers each to every other active
 * administrator, deletes it and records the kind's own action; and the identity erasure deletes what is still owed.
 *
 * **The seeds are committed, not rolled back**, for the reason {@see PrivilegedLockoutAlertFunctionalTest} gives: the
 * delivery's audit row is written under `IdentityRowLock`, which refuses to start inside an open transaction. Every
 * seeded identity, its factor and key, its rows, its audit rows and its events are deleted in `tearDown`.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the second step, the reset, the erasure, the tick, the rows and the
 *                                                   mail capture
 */
#[CoversClass(VerifySecondStep::class)]
#[CoversClass(ResetSecondFactor::class)]
#[CoversClass(DeliverOwedAdministratorAlerts::class)]
#[CoversClass(DeliverOwedAdministratorAlertsHandler::class)]
#[CoversClass(DoctrineOwedAdministratorAlertRepository::class)]
#[CoversClass(EraseIdentitySubject::class)]
final class OwedAdministratorAlertFunctionalTest extends KernelTestCase
{
    use ResolvesContainerServices;
    use SeatsAnEnabledSecondFactor;
    use SeatsAnOrganization;

    private const string LOCK_ALERT_SUBJECT = 'Two-step verification locked on an ERPify administrator account';

    private const string RESET_ALERT_SUBJECT = 'Two-step verification reset on an ERPify administrator account';

    private EntityManagerInterface $entityManager;

    private Connection $connection;

    /** @var list<string> the identities this test committed, removed in `tearDown` */
    private array $seeded = [];

    /** @var list<string> the keystore scopes the seated factors created, removed in `tearDown` */
    private array $seatedScopes = [];

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();

        $this->entityManager = $this->service(EntityManagerInterface::class);
        $this->connection = $this->entityManager->getConnection();
    }

    protected function tearDown(): void
    {
        $subjectColumns = [
            'identity_owed_administrator_alert' => 'user_id',
            'identity_totp_factor' => 'user_id',
            'iam_session' => 'user_id',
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

        foreach ($this->seatedScopes as $scope) {
            $this->connection->executeStatement(
                'DELETE FROM dek_keystore WHERE encryption_scope_id = :scope',
                ['scope' => $scope],
            );
        }

        $this->entityManager->clear();

        parent::tearDown();
    }

    /**
     * Each alert is owed by the act that causes it, in that act's unit; a reset of the locked factor deletes the row
     * the lock lived on and leaves the lock's alert owed; the tick then delivers both, deletes both and records each.
     */
    public function testTheLockAndTheResetEachOweAnAlertThatOutlivesTheFactorAndTheTickDeliversThem(): void
    {
        [$lockedId, $lockedEmail] = $this->seed();
        [, $otherEmail] = $this->seed();
        $this->seat($lockedId);
        $this->connection->executeStatement(
            'UPDATE identity_totp_factor SET failed_code_attempts = :count WHERE user_id = CAST(:id AS uuid)',
            ['count' => TotpFactor::MAX_FAILED_CODES - 1, 'id' => $lockedId],
        );

        $verdict = $this->service(VerifySecondStep::class)->verify($lockedId, $this->wrongFactorCode());
        $this->entityManager->clear();

        $this->assertSame(SecondStepVerdict::Refused, $verdict);
        $this->assertTrue($this->secondStepIsLocked($lockedId));
        $this->assertSame(['second-step-lock'], $this->kindsOwedAbout($lockedId), 'the locking refusal owed nothing');

        $this->service(ResetSecondFactor::class)->run($lockedId, LockedFactorConfirmation::Given);
        $this->entityManager->clear();

        $this->assertSame(0, $this->factorRowsOf($lockedId));
        $this->assertSame(['factor-reset', 'second-step-lock'], $this->kindsOwedAbout($lockedId));
        $this->assertSame([], $this->mailedAmong([$lockedEmail, $otherEmail], self::LOCK_ALERT_SUBJECT));
        $this->assertSame([], $this->mailedAmong([$lockedEmail, $otherEmail], self::RESET_ALERT_SUBJECT));

        $this->tick();
        $this->tick();

        $this->assertSame([$otherEmail], $this->mailedAmong([$lockedEmail, $otherEmail], self::LOCK_ALERT_SUBJECT));
        $this->assertSame([$otherEmail], $this->mailedAmong([$lockedEmail, $otherEmail], self::RESET_ALERT_SUBJECT));
        $this->assertSame([], $this->kindsOwedAbout($lockedId), 'a delivered alert is still owed');
        $this->assertSame(1, $this->auditRowsOf($lockedId, 'SECOND_FACTOR_LOCK_ADMINISTRATORS_ALERTED'));
        $this->assertSame(1, $this->auditRowsOf($lockedId, 'SECOND_FACTOR_RESET_ADMINISTRATORS_ALERTED'));
    }

    /**
     * The one alert the lock owes becomes one for each organization the person administers. The lock itself is in
     * neither trail, so what each is told to look for is its own alert, which is there and names the account.
     */
    public function testALockOfAPersonOfTwoOrganizationsIsToldInEach(): void
    {
        $elsewhere = FixedTenantContext::OTHER_ORGANIZATION_ID;
        [$lockedId, $lockedEmail] = $this->seed();
        $this->seatMember($lockedId, $elsewhere, [Role::ADMIN->value]);
        [, $here] = $this->seed();
        [, $there] = $this->seed($elsewhere);
        $this->seat($lockedId);
        $this->connection->executeStatement(
            'UPDATE identity_totp_factor SET failed_code_attempts = :count WHERE user_id = CAST(:id AS uuid)',
            ['count' => TotpFactor::MAX_FAILED_CODES - 1, 'id' => $lockedId],
        );
        $this->service(VerifySecondStep::class)->verify($lockedId, $this->wrongFactorCode());
        $this->entityManager->clear();

        $this->tick();
        $this->tick();

        $told = $this->mailedAmong([$lockedEmail, $here, $there], self::LOCK_ALERT_SUBJECT);
        \sort($told);
        $expected = [$here, $there];
        \sort($expected);
        $this->assertSame($expected, $told);
        $this->assertSame([], $this->kindsOwedAbout($lockedId));

        $organizationsSaying = fn (string $action): array => OwnerConnection::beside($this->connection)
            ->fetchFirstColumn(
                'SELECT organization_id FROM audit_log WHERE action = :action AND resource_id = CAST(:id AS uuid) '
                . 'AND organization_id IS NOT NULL ORDER BY organization_id',
                ['action' => $action, 'id' => $lockedId],
            )
        ;
        $both = [FixedTenantContext::ORGANIZATION_ID, $elsewhere];
        \sort($both);
        $this->assertSame([], $organizationsSaying('SECOND_FACTOR_LOCKED'));
        $this->assertSame($both, $organizationsSaying('SECOND_FACTOR_LOCK_ADMINISTRATORS_ALERTED'));
    }

    /**
     * One organization owes more than a tick reads, all of it due before the one alert of another, which is told in
     * the same tick all the same.
     */
    public function testAnOrganizationThatOwesManyDoesNotHoldBackAnothersOne(): void
    {
        $elsewhere = FixedTenantContext::OTHER_ORGANIZATION_ID;
        [$busy] = $this->seed();
        [$waiting] = $this->seed($elsewhere);
        [, $told] = $this->seed($elsewhere);
        $alerts = $this->service(OwedAdministratorAlertRepository::class);

        for ($owed = 0; $owed <= DeliverOwedAdministratorAlerts::BATCH; ++$owed) {
            $alerts->owe(OwedAdministratorAlert::owe(
                AdministratorAlertKind::FactorReset,
                $busy,
                FixedTenantContext::ORGANIZATION_ID,
            ));
        }

        $alerts->owe(OwedAdministratorAlert::owe(AdministratorAlertKind::FactorReset, $waiting, $elsewhere));
        $this->connection->executeStatement(
            "UPDATE identity_owed_administrator_alert SET next_attempt_at = next_attempt_at - INTERVAL '1 hour' "
            . 'WHERE user_id = CAST(:id AS uuid)',
            ['id' => $busy],
        );
        $this->entityManager->clear();

        $this->tick();

        $this->assertSame([$told], $this->mailedAmong([$told], self::RESET_ALERT_SUBJECT));
        $this->assertSame([], $this->kindsOwedAbout($waiting));
        $this->assertCount(2, $this->kindsOwedAbout($busy), 'the tick read more than its batch');
    }

    /**
     * The reset's obligation is written inside its transaction: a reset refused under the factor's lock rolls back,
     * and with it the alert it would have owed.
     */
    public function testARefusedResetOwesNothing(): void
    {
        [$lockedId] = $this->seed();
        $this->seat($lockedId);
        $this->lockSecondStepOf($lockedId);

        try {
            $this->service(ResetSecondFactor::class)->run($lockedId);
            $this->fail('an unconfirmed reset of a locked factor went through');
        } catch (LockedFactorResetUnconfirmed) {
            $this->entityManager->clear();
            $this->assertSame([], $this->kindsOwedAbout($lockedId));
            $this->assertSame(1, $this->factorRowsOf($lockedId));
        }
    }

    /**
     * The alerts still owed about a person name them, so the identity erasure deletes them with the identity; an
     * alert owed about somebody else stays.
     */
    public function testTheIdentityErasureDeletesTheAlertsOwedAboutTheSubjectAlone(): void
    {
        [$erasedId] = $this->seed();
        [$keptId] = $this->seed();
        $alerts = $this->service(OwedAdministratorAlertRepository::class);
        $alerts->owe(OwedAdministratorAlert::owe(AdministratorAlertKind::SecondStepLock, $erasedId));
        $alerts->owe(OwedAdministratorAlert::owe(AdministratorAlertKind::FactorReset, \strtoupper($erasedId)));
        $alerts->owe(OwedAdministratorAlert::owe(AdministratorAlertKind::FactorReset, $keptId));

        $this->entityManager->clear();

        $this->service(EraseIdentitySubject::class)->execute($erasedId);
        $this->entityManager->clear();

        $this->assertSame([], $this->kindsOwedAbout($erasedId));
        $this->assertSame(['factor-reset'], $this->kindsOwedAbout($keptId));
    }

    /**
     * A kind this release does not know — written by a later release and read by an earlier one after a rollback —
     * is skipped by the due rows rather than failing the hydration of the whole batch, and stays owed for the release
     * that knows it.
     */
    #[TestWith([null])]
    #[TestWith([FixedTenantContext::ORGANIZATION_ID])]
    public function testARowOfAnUnknownKindIsSkippedAndTheOthersAreStillDue(?string $organizationId): void
    {
        [$subjectId] = $this->seed();
        $alerts = $this->service(OwedAdministratorAlertRepository::class);
        $known = OwedAdministratorAlert::owe(AdministratorAlertKind::FactorReset, $subjectId, $organizationId);
        $alerts->owe($known);
        $unknownId = Uuid::generate();
        $this->connection->executeStatement(
            'INSERT INTO identity_owed_administrator_alert '
            . '(id, user_id, kind, organization_id, created_at, attempts, next_attempt_at) '
            . "VALUES (CAST(:id AS uuid), CAST(:user AS uuid), 'a-kind-from-a-later-release', "
            . "CAST(:organization AS uuid), TIMESTAMP '2000-01-01 00:00:00', 0, TIMESTAMP '2000-01-01 00:00:00')",
            ['id' => $unknownId, 'user' => $subjectId, 'organization' => $organizationId],
        );
        $this->entityManager->clear();

        $now = new DateTimeImmutable('2999-01-01T00:00:00+00:00');
        $due = null === $organizationId
            ? $alerts->dueOfNoOrganization($now, DeliverOwedAdministratorAlerts::BATCH)
            : $alerts->due($now, DeliverOwedAdministratorAlerts::BATCH);
        $dueIds = \array_map(static fn (OwedAdministratorAlert $alert): ?string => $alert->getId(), $due);

        $this->assertContains($known->getId(), $dueIds);
        $this->assertNotContains($unknownId, $dueIds);
        $this->assertSame(['a-kind-from-a-later-release', 'factor-reset'], $this->kindsOwedAbout($subjectId));
    }

    /**
     * The delivery discharges what is on the row by then, and the sweep that owes lockouts adds them to what is: both
     * read past the copy this process already holds.
     */
    public function testARowIsReadAgainAsItStandsBeforeItIsChanged(): void
    {
        [$subjectId] = $this->seed();
        $alerts = $this->service(OwedAdministratorAlertRepository::class);
        $latest = new DateTimeImmutable('2041-03-07T10:15:20+00:00');
        $held = OwedAdministratorAlert::oweOfLockouts(
            $subjectId,
            FixedTenantContext::ORGANIZATION_ID,
            new OwedLockouts(2, 2, $latest),
        );
        $alerts->owe($held);
        $alerts->owe(OwedAdministratorAlert::owe(
            AdministratorAlertKind::FactorReset,
            $subjectId,
            FixedTenantContext::ORGANIZATION_ID,
        ));
        $this->connection->executeStatement(
            'UPDATE identity_owed_administrator_alert SET occurrences = 5 WHERE id = CAST(:id AS uuid)',
            ['id' => $held->getId()],
        );

        $this->entityManager->wrapInTransaction(function () use ($alerts, $held, $subjectId): void {
            $this->assertSame(5, $alerts->refreshForUpdate($held)?->occurrences());
            $this->connection->executeStatement(
                'UPDATE identity_owed_administrator_alert SET occurrences = 6 WHERE id = CAST(:id AS uuid)',
                ['id' => $held->getId()],
            );
            $found = $alerts->ofLockoutsForUpdate(\strtoupper($subjectId), FixedTenantContext::ORGANIZATION_ID);
            $this->assertSame([$held->getId(), 6], [$found?->getId(), $found?->occurrences()]);
            $this->assertNotInstanceOf(
                OwedAdministratorAlert::class,
                $alerts->ofLockoutsForUpdate($subjectId, FixedTenantContext::OTHER_ORGANIZATION_ID),
            );
        });

        $this->connection->executeStatement(
            'DELETE FROM identity_owed_administrator_alert WHERE id = CAST(:id AS uuid)',
            ['id' => $held->getId()],
        );
        $this->entityManager->wrapInTransaction(function () use ($alerts, $held): void {
            $this->assertNotInstanceOf(OwedAdministratorAlert::class, $alerts->refreshForUpdate($held));
        });
    }

    private function tick(): void
    {
        $this->service(DeliverOwedAdministratorAlertsHandler::class)(new DeliverOwedAdministratorAlertsMessage());
        $this->entityManager->clear();
    }

    /**
     * @return array{string, string} an active administrator's id and address
     */
    private function seed(string $organizationId = FixedTenantContext::ORGANIZATION_ID): array
    {
        $id = Uuid::generate();
        $email = \sprintf('owed-alert-%s@erpify.test', \str_replace('-', '', $id));
        $user = User::register($id, $email, HashedPassword::fromHash('hashed-' . $id));
        $user->pullDomainEvents();

        $this->entityManager->persist($user);
        $this->entityManager->flush();
        $this->entityManager->clear();
        $this->seatMember($id, $organizationId, [Role::ADMIN->value]);
        $this->seeded[] = $id;

        return [$id, $email];
    }

    private function seat(string $userId): void
    {
        $this->seatEnabledFactor($userId);

        $scopeId = $this->connection->fetchOne(
            'SELECT scope_id FROM identity_totp_factor WHERE user_id = CAST(:id AS uuid)',
            ['id' => $userId],
        );
        $this->assertIsString($scopeId);
        $this->seatedScopes[] = TotpSecretVault::scopeOf($scopeId)->toString();
    }

    /**
     * @return list<string> the kinds still owed about `$userId`, sorted
     */
    private function kindsOwedAbout(string $userId): array
    {
        $kinds = $this->connection->fetchFirstColumn(
            'SELECT kind FROM identity_owed_administrator_alert WHERE user_id = CAST(:id AS uuid) ORDER BY kind',
            ['id' => $userId],
        );

        return \array_map(static fn (mixed $kind): string => \is_string($kind) ? $kind : '', $kinds);
    }

    private function factorRowsOf(string $userId): int
    {
        $count = $this->connection->fetchOne(
            'SELECT count(*) FROM identity_totp_factor WHERE user_id = CAST(:id AS uuid)',
            ['id' => $userId],
        );
        $this->assertIsNumeric($count);

        return (int) $count;
    }

    /**
     * @param list<string> $among
     *
     * @return list<string> the addresses among `$among` a mail titled `$subject` reached, once per mail
     */
    private function mailedAmong(array $among, string $subject): array
    {
        $logger = self::getContainer()->get('mailer.message_logger_listener');
        $this->assertInstanceOf(MessageLoggerListener::class, $logger);
        $recipients = [];

        foreach ($logger->getEvents()->getMessages() as $message) {
            if (!$message instanceof Email || $subject !== $message->getSubject()) {
                continue;
            }

            foreach ($message->getTo() as $address) {
                if (\in_array($address->getAddress(), $among, true)) {
                    $recipients[] = $address->getAddress();
                }
            }
        }

        return $recipients;
    }
}
