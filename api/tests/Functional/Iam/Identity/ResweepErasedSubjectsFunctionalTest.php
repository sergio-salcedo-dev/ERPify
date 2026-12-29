<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Identity;

use DateInterval;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Erpify\Iam\Identity\Application\FulfilIdentityErasure;
use Erpify\Iam\Identity\Application\ResweepErasedSubjects;
use Erpify\Iam\Identity\Infrastructure\Persistence\Doctrine\DoctrineErasureResweepRepository;
use Erpify\Iam\Preferences\Application\UpdateUserPreferences;
use Erpify\Iam\Preferences\Domain\Enum\Theme;
use Erpify\Iam\Session\Domain\Entity\Session;
use Erpify\Iam\Session\Domain\Repository\SessionRepository;
use Erpify\Iam\Session\Domain\SessionId;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Clock\Domain\SystemClock;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\DataFixtures\UserFixtureFactory;
use Erpify\Tests\Double\Clock\FixedClock;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Functional\SeatsAnOrganization;
use Erpify\Tests\Support\PHPUnit\FreezeSystemClockExtension;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Clock as SymfonyClockFacade;
use Symfony\Component\Clock\MockClock;

/**
 * The re-sweep over the real adapters: a committed erasure, then rows a late writer commits naming the
 * subject on every surface the passes cover — both audit axes, `event_store` and `iam_session` — then a tick.
 *
 * The late rows are inserted directly rather than through the writers that produce them in production, and
 * that is the point: the mechanism is meant to hold whoever wrote the row, so the test must not depend on
 * which writer it was. The erasure is the real use case, because what is under test is that it schedules the
 * re-sweep in the transaction it commits.
 *
 * Everything runs inside one rolled-back transaction; ids are per run, and the pending table is emptied inside
 * that transaction, because the re-sweep reads it whole and a subject another test committed would otherwise
 * add its own rewrites to the totals asserted here.
 *
 * Its object coupling is the re-sweep's own: building it names every pass the erasure runs, and a double or
 * an adapter for each.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
#[CoversClass(ResweepErasedSubjects::class)]
#[CoversClass(DoctrineErasureResweepRepository::class)]
final class ResweepErasedSubjectsFunctionalTest extends KernelTestCase
{
    use ResolvesContainerServices;
    use SeatsAnOrganization;

    private Connection $connection;

    private string $subjectId;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();

        $this->connection = $this->service(EntityManagerInterface::class)->getConnection();
        $this->connection->beginTransaction();
        $this->enterOrganization();
        $this->connection->executeStatement('DELETE FROM identity_erasure_resweep');

        $this->subjectId = Uuid::generate();
    }

    protected function tearDown(): void
    {
        FreezeSystemClockExtension::pin();

        if (isset($this->connection) && $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    #[Test]
    public function aRowCommittedAfterTheErasureIsRewrittenOnTheNextTickWhoeverWroteIt(): void
    {
        $this->eraseALiveSubject();
        $scheduled = $this->rowsNamingTheSubject('identity_erasure_resweep', 'subject_id');
        $this->assertSame(1, $scheduled, 'the erasure scheduled it');

        $lateActorRow = $this->insertLateActorRow();
        $this->insertLateResourceRow();
        $this->insertLateEvent();
        $this->insertLateSession();
        $this->insertLatePreferences();

        $rewritten = $this->resweep()->resweep();

        $this->assertSame(5, $rewritten);
        $this->assertSame(0, $this->rowsNamingTheSubject('iam_user_preferences', 'user_id'), 'preferences');
        $this->assertSame(0, $this->rowsNamingTheSubject('audit_log', 'actor_id'), 'actor axis');
        $this->assertSame(0, $this->rowsNamingTheSubject('audit_log', 'resource_id'), 'resource axis');
        $this->assertSame(0, $this->rowsNamingTheSubject('event_store', 'aggregate_id'), 'business log');
        $this->assertSame(0, $this->rowsNamingTheSubject('iam_session', 'user_id'), 'session store');

        $this->assertSame(
            0,
            $this->rowCount(
                'SELECT COUNT(*) FROM audit_log WHERE correlation_id IS NOT NULL '
                . "AND (actor_erased OR resource_erased OR action = 'GDPR_ERASURE_EXECUTED')",
                [],
            ),
            'neither a row the tick anonymised nor its evidence joins to the logs of a request',
        );

        // One pseudonym for the whole tick, read off the late row itself, and a compliance entry carrying it
        // (D4.1) — never the subject.
        $pseudonym = $this->connection->fetchOne(
            'SELECT actor_id FROM audit_log WHERE id = CAST(:id AS UUID) AND actor_erased',
            ['id' => $lateActorRow],
        );
        $this->assertIsString($pseudonym);
        $this->assertSame(
            1,
            $this->rowCount(
                "SELECT COUNT(*) FROM audit_log WHERE action = 'GDPR_ERASURE_EXECUTED' "
                . "AND actor_type = 'system' AND metadata->>'resweep' = 'true' "
                . "AND metadata->>'anonymized_actor_id' = :p",
                ['p' => $pseudonym],
            ),
        );
        $this->assertSame(
            1,
            $this->rowCount(
                'SELECT COUNT(*) FROM event_store WHERE aggregate_id = CAST(:p AS UUID) '
                . "AND NOT jsonb_exists(metadata, 'correlation_id')",
                ['p' => $pseudonym],
            ),
        );

        // The window is still open, so the subject is kept for the next tick.
        $this->assertSame(1, $this->rowsNamingTheSubject('identity_erasure_resweep', 'subject_id'));
    }

    #[Test]
    public function aSecondTickOverCleanTablesRewritesNothingAndWritesNoEvidence(): void
    {
        $this->eraseALiveSubject();
        $this->insertLateActorRow();
        $this->resweep()->resweep();
        $evidenceBefore = $this->resweepEvidenceRows();

        $this->assertSame(0, $this->resweep()->resweep());
        $this->assertSame($evidenceBefore, $this->resweepEvidenceRows());
    }

    /**
     * Carrying one pseudonym across ticks would need it stored beside the real id — the mapping D4 vetoes — so
     * each tick that finds something mints its own.
     */
    #[Test]
    public function eachTickThatRewritesSomethingMintsAPseudonymOfItsOwn(): void
    {
        $this->eraseALiveSubject();
        $firstLateRow = $this->insertLateActorRow();
        $this->resweep()->resweep();
        $secondLateRow = $this->insertLateActorRow();
        $this->resweep()->resweep();

        $first = $this->erasedActorOf($firstLateRow);
        $second = $this->erasedActorOf($secondLateRow);

        $this->assertNotSame($first, $second);
    }

    #[Test]
    public function theTickAfterTheWindowClosesSweepsOnceMoreAndForgetsTheSubject(): void
    {
        $this->eraseALiveSubject();
        $this->travel('PT1H1S');
        $this->insertLateActorRow();

        $this->assertSame(1, $this->resweep()->resweep(), 'the closing tick still sweeps');
        $this->assertSame(0, $this->rowsNamingTheSubject('audit_log', 'actor_id'));
        $forgotten = $this->rowsNamingTheSubject('identity_erasure_resweep', 'subject_id');
        $this->assertSame(0, $forgotten, 'and then forgets');

        // Forgotten means outside the mechanism: a row committed after the window is not reached, which is the
        // residual the product owner accepted rather than an accident.
        $this->insertLateActorRow();
        $this->assertSame(0, $this->resweep()->resweep());
        $this->assertSame(1, $this->rowsNamingTheSubject('audit_log', 'actor_id'));
    }

    #[Test]
    public function aSubjectErasedAgainInsideItsWindowRestartsItInsteadOfFailingTheErasure(): void
    {
        // An identity recreated under the same id — a fixture or seed with fixed ids — and erased again. A plain
        // insert would fail that erasure on the unique index, with the subject's id in the driver's DETAIL line.
        $this->eraseALiveSubject();
        $first = $this->scheduledAt();
        $this->travel('PT30M');

        $this->eraseALiveSubject();

        $this->assertSame(1, $this->rowsNamingTheSubject('identity_erasure_resweep', 'subject_id'));
        $this->assertGreaterThan($first, $this->scheduledAt(), 'the second erasure owns a window of its own');
    }

    #[Test]
    public function aSubjectNobodyScheduledIsNeverTouched(): void
    {
        // The re-sweep matches by value across every aggregate, so the only ids it may be handed are the ones
        // an erasure proved to be people. A row naming an id that was never erased stays exactly as written.
        $this->insertLateActorRow();
        $this->insertLateEvent();

        $this->resweep()->resweep();

        $this->assertSame(1, $this->rowsNamingTheSubject('audit_log', 'actor_id'));
        $this->assertSame(1, $this->rowsNamingTheSubject('event_store', 'aggregate_id'));
    }

    private function eraseALiveSubject(): void
    {
        $entityManager = $this->service(EntityManagerInterface::class);
        $entityManager->persist(UserFixtureFactory::create(
            $this->subjectId,
            \sprintf('resweep-%s@erpify.test', $this->subjectId),
            'resweep-password',
            [Role::VIEWER->value],
        ));
        $entityManager->flush();
        $entityManager->clear();

        $erasure = $this->service(FulfilIdentityErasure::class)->execute($this->subjectId);
        $this->assertTrue($erasure->identityErased);
        $entityManager->clear();
    }

    private function scheduledAt(): string
    {
        $scheduledAt = $this->connection->fetchOne(
            'SELECT created_at FROM identity_erasure_resweep WHERE subject_id = CAST(:id AS UUID)',
            ['id' => $this->subjectId],
        );
        $this->assertIsString($scheduledAt);

        return $scheduledAt;
    }

    private function resweep(): ResweepErasedSubjects
    {
        return $this->service(ResweepErasedSubjects::class);
    }

    /**
     * Both time sources, since the container's clock reads Symfony's global one and the aggregate stamp reads
     * the ambient one; `tearDown()` restores the suite pin.
     */
    private function travel(string $interval): void
    {
        $later = SystemClock::now()->add(new DateInterval($interval));

        SystemClock::set(new FixedClock($later));
        SymfonyClockFacade::set(new MockClock($later));
    }

    private function insertLateActorRow(): string
    {
        return $this->insertAuditRow(actorId: $this->subjectId, resourceType: 'Bank', resourceId: Uuid::generate());
    }

    private function erasedActorOf(string $auditRowId): string
    {
        $pseudonym = $this->connection->fetchOne(
            'SELECT actor_id FROM audit_log WHERE id = CAST(:id AS UUID) AND actor_erased',
            ['id' => $auditRowId],
        );
        $this->assertIsString($pseudonym);

        return $pseudonym;
    }

    private function insertLateResourceRow(): void
    {
        $this->insertAuditRow(
            actorId: null,
            resourceType: FulfilIdentityErasure::SUBJECT_RESOURCE_TYPE,
            resourceId: $this->subjectId,
        );
    }

    private function insertAuditRow(?string $actorId, string $resourceType, string $resourceId): string
    {
        $id = Uuid::generate();
        $this->connection->executeStatement(
            'INSERT INTO audit_log '
            . '(id, level, action, actor_type, actor_id, correlation_id, resource_type, resource_id, '
            . 'metadata, actor_erased, resource_erased, occurred_on) '
            . 'VALUES (CAST(:id AS UUID), :level, :action, :actorType, CAST(:actorId AS UUID), :correlationId, '
            . ':resourceType, :resourceId, :metadata, FALSE, FALSE, :occurredOn)',
            [
                'id' => $id,
                'level' => 'activity',
                'action' => 'API_REQUEST',
                'actorType' => null === $actorId ? 'anonymous' : 'user',
                'actorId' => $actorId,
                'correlationId' => Uuid::generate(),
                'resourceType' => $resourceType,
                'resourceId' => $resourceId,
                'metadata' => '{}',
                'occurredOn' => SystemClock::now()->format('Y-m-d H:i:sP'),
            ],
        );

        return $id;
    }

    private function insertLateEvent(): void
    {
        $this->connection->executeStatement(
            'INSERT INTO event_store (event_id, aggregate_id, aggregate_type, aggregate_version, event_name, '
            . 'event_version, payload, metadata, tenant_id, occurred_on, recorded_on) '
            . 'VALUES (CAST(:event_id AS UUID), CAST(:aggregate_id AS UUID), :aggregate_type, 1, :event_name, '
            . "1, CAST('{}' AS JSONB), jsonb_build_object('correlation_id', CAST(:correlation_id AS TEXT)), "
            . 'NULL, :occurred_on, :occurred_on)',
            [
                'event_id' => Uuid::generate(),
                'correlation_id' => Uuid::generate(),
                'aggregate_id' => $this->subjectId,
                'aggregate_type' => 'Iam.Session',
                'event_name' => 'erpify.session.revoked',
                'occurred_on' => SystemClock::now()->format('Y-m-d H:i:sP'),
            ],
        );
    }

    private function insertLateSession(): void
    {
        $session = Session::start(
            SessionId::generate()->toString(),
            $this->subjectId,
            $this->seatOrganization(),
            'Late device',
            '203.0.113.7',
            SystemClock::now()->add(new DateInterval('P1D')),
        );
        $session->pullDomainEvents();

        $this->service(SessionRepository::class)->save($session);
    }

    /**
     * What a theme write admitted before the erasure committed leaves behind: a row for a person who is gone.
     */
    private function insertLatePreferences(): void
    {
        $this->service(UpdateUserPreferences::class)->update($this->subjectId, Theme::DARK, null);
        $this->assertSame(1, $this->rowsNamingTheSubject('iam_user_preferences', 'user_id'));
    }

    private function rowsNamingTheSubject(string $table, string $column): int
    {
        return $this->rowCount(
            \sprintf('SELECT COUNT(*) FROM %s WHERE %s = CAST(:id AS UUID)', $table, $column),
            ['id' => $this->subjectId],
        );
    }

    private function resweepEvidenceRows(): int
    {
        return $this->rowCount(
            "SELECT COUNT(*) FROM audit_log WHERE action = 'GDPR_ERASURE_EXECUTED' AND metadata->>'resweep' = 'true'",
        );
    }

    /**
     * @param array<string, string> $parameters
     */
    private function rowCount(string $sql, array $parameters = []): int
    {
        // The rows are not committed, and the application is shown those of the event log by the id they are about.
        $count = $this->rowSecurity()->provenBy(
            $parameters['id'] ?? $parameters['p'] ?? $this->subjectId,
            fn (): mixed => $this->connection->fetchOne($sql, $parameters),
        );
        $this->assertIsNumeric($count);

        return (int) $count;
    }
}
