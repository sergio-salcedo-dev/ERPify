<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Identity;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Erpify\Iam\Identity\Domain\Entity\NoticeRetry;
use Erpify\Iam\Identity\Domain\Entity\TotpFactor;
use Erpify\Iam\Identity\Domain\Entity\User;
use Erpify\Iam\Identity\Domain\HashedPassword;
use Erpify\Iam\Identity\Domain\OverdueNotice;
use Erpify\Iam\Identity\Domain\OverdueNoticeSource;
use Erpify\Iam\Identity\Infrastructure\Persistence\Doctrine\DbalOverdueNoticeDirectory;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The three rows a notice can be owed from, over real Postgres and through the aggregates' own mapping, in a
 * transaction that is rolled back. Other rows of the database are read past: the assertions are about the ids seeded.
 *
 * @internal
 */
#[CoversClass(DbalOverdueNoticeDirectory::class)]
#[CoversClass(NoticeRetry::class)]
final class DbalOverdueNoticeDirectoryTest extends KernelTestCase
{
    use ResolvesContainerServices;

    private const string FAILED_AT = '2041-03-07T10:15:20+00:00';

    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private DbalOverdueNoticeDirectory $directory;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = $this->service(EntityManagerInterface::class);
        $this->connection = $this->entityManager->getConnection();
        $this->directory = new DbalOverdueNoticeDirectory($this->connection);
        $this->connection->beginTransaction();
    }

    protected function tearDown(): void
    {
        $this->connection->rollBack();
        parent::tearDown();
    }

    public function testEachSourceIsReadWithItsAgeAndAttemptsAndMarkedAlone(): void
    {
        $failedAt = new DateTimeImmutable(self::FAILED_AT);
        $owner = $this->lockedOwner();
        $owner->recordUndeliveredLockoutNotice($failedAt);
        $owner->recordUndeliveredLockoutNotice($failedAt->modify('+1 hour'));

        $factor = TotpFactor::enrol(
            Uuid::generate(),
            (string) $owner->getId(),
            Uuid::generate(),
            'sealed',
            $failedAt,
        );
        $factor->recordUndeliveredNotice($failedAt->modify('+1 minute'));

        $this->entityManager->persist($owner);
        $this->entityManager->persist($factor);
        $this->entityManager->flush();
        $alertId = $this->oweAnAlertOfAKindOfALaterRelease($owner);

        $seeded = [$alertId, (string) $owner->getId(), (string) $factor->getId()];

        $this->assertSame([], $this->readAt($failedAt->modify('-1 second'), $seeded));

        $read = $this->readAt($failedAt->modify('+1 day'), $seeded);
        $this->assertSame(
            [
                [OverdueNoticeSource::AdministratorAlert, $alertId, '2041-03-07 10:15:20', 4],
                [OverdueNoticeSource::SignInLockout, $owner->getId(), '2041-03-07 10:15:20', 2],
                [OverdueNoticeSource::SecondStep, $factor->getId(), '2041-03-07 10:16:20', 1],
            ],
            $this->factsOf($read, $seeded),
        );

        $later = $failedAt->modify('+2 days');
        $this->directory->markReported(
            \array_values(\array_filter(
                $read,
                static fn (OverdueNotice $notice): bool => OverdueNoticeSource::SecondStep !== $notice->source,
            )),
            $later,
        );

        $this->assertSame(
            [false, false, true],
            \array_map(
                static fn (OverdueNotice $notice): bool => $notice->isToReportAt($later),
                $this->readAt($later, $seeded),
            ),
            'only what was reported is marked',
        );
    }

    /** What a notice discharged, or a deactivation did, is no longer reported as failing. */
    public function testAnOwnerWhoWasReachedOrRetiredIsNotReported(): void
    {
        $failedAt = new DateTimeImmutable(self::FAILED_AT);
        $reached = $this->lockedOwner();
        $reached->recordUndeliveredLockoutNotice($failedAt);
        $reached->markLockoutNotified(1, $failedAt);

        $retired = $this->lockedOwner();
        $retired->recordUndeliveredLockoutNotice($failedAt);
        $retired->deactivate();

        $retiredWhileItsMailWasInFlight = $this->lockedOwner();
        $retiredWhileItsMailWasInFlight->deactivate();
        $retiredWhileItsMailWasInFlight->recordUndeliveredLockoutNotice($failedAt);

        $seeded = [];

        foreach ([$reached, $retired, $retiredWhileItsMailWasInFlight] as $user) {
            $user->pullDomainEvents();
            $this->entityManager->persist($user);
            $seeded[] = (string) $user->getId();
        }

        $this->entityManager->flush();

        $this->assertSame([], $this->readAt($failedAt->modify('+1 year'), $seeded));
    }

    /**
     * @param list<string> $ids
     *
     * @return list<OverdueNotice>
     */
    private function readAt(DateTimeImmutable $instant, array $ids): array
    {
        return \array_values(\array_filter(
            $this->directory->reachingNobodySince($instant),
            static fn (OverdueNotice $notice): bool => \in_array($notice->id, $ids, true),
        ));
    }

    /**
     * @param list<OverdueNotice> $notices
     * @param list<string>        $order   the order in which to give them: two failed at one instant
     *
     * @return list<array{OverdueNoticeSource, string, string, int}>
     */
    private function factsOf(array $notices, array $order): array
    {
        \usort($notices, static fn (OverdueNotice $left, OverdueNotice $right): int => \array_search(
            $left->id,
            $order,
            true,
        ) <=> \array_search($right->id, $order, true));

        return \array_map(static fn (OverdueNotice $notice): array => [
            $notice->source,
            $notice->id,
            $notice->since->format('Y-m-d H:i:s'),
            $notice->attempts,
        ], $notices);
    }

    private function lockedOwner(): User
    {
        $id = Uuid::generate();
        $user = User::register(
            $id,
            \sprintf('overdue-%s@erpify.test', \str_replace('-', '', $id)),
            HashedPassword::fromHash('hashed-' . $id),
        );

        for ($attempt = 0; $attempt < User::MAX_FAILED_ATTEMPTS; ++$attempt) {
            $user->recordFailedAttempt(new DateTimeImmutable(self::FAILED_AT));
        }

        $user->pullDomainEvents();

        return $user;
    }

    /** This release cannot deliver it, which is one more reason to hear that it stays. */
    private function oweAnAlertOfAKindOfALaterRelease(User $about): string
    {
        $id = Uuid::generate();
        $this->connection->executeStatement(
            'INSERT INTO identity_owed_administrator_alert (id, user_id, kind, created_at, attempts, next_attempt_at) '
            . "VALUES (CAST(:id AS uuid), CAST(:user AS uuid), 'a-kind-from-a-later-release', "
            . "TIMESTAMP '2041-03-07 10:15:20', 4, TIMESTAMP '2041-03-07 10:15:20')",
            ['id' => $id, 'user' => $about->getId()],
        );

        return $id;
    }
}
