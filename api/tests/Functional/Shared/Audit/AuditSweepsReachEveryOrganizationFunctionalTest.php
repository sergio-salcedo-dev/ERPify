<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Shared\Audit;

use DateTimeImmutable;
use Erpify\Shared\Audit\Application\AuditLogPruner;
use Erpify\Shared\Audit\Application\CorrelatedErasureEntries;
use Erpify\Shared\Audit\Application\PeopleNamedByOrganization;
use Erpify\Shared\Audit\Application\PersonResourceReferences;
use Erpify\Shared\Audit\Application\SubjectErasureReconciler;
use Erpify\Shared\Audit\Domain\AuditRetentionPolicy;
use Erpify\Shared\Audit\Infrastructure\Persistence\DbalAuditLogPruner;
use Erpify\Shared\Audit\Infrastructure\Persistence\DbalCorrelatedErasureEntries;
use Erpify\Shared\Audit\Infrastructure\Persistence\DbalPeopleNamedByOrganization;
use Erpify\Shared\Audit\Infrastructure\Persistence\DbalPersonResourceReferences;
use Erpify\Shared\Audit\Infrastructure\Persistence\DbalSubjectErasureReconciler;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The scheduled work over the trail, as the container wires it and with nobody in context: held to an organization it
 * would find no row, report success and leave the rows of everybody past their retention, or a person unaccounted for.
 *
 * @internal
 */
#[CoversClass(DbalAuditLogPruner::class)]
#[CoversClass(DbalCorrelatedErasureEntries::class)]
#[CoversClass(DbalPersonResourceReferences::class)]
#[CoversClass(DbalSubjectErasureReconciler::class)]
#[CoversClass(DbalPeopleNamedByOrganization::class)]
final class AuditSweepsReachEveryOrganizationFunctionalTest extends KernelTestCase
{
    use PlantsAuditRowsOfEveryone;
    use ResolvesContainerServices;

    /** Older than any other row of the suite, so that a threshold just past it prunes these alone. */
    private const string ANCIENT = '1990-01-01 00:00:00+00';

    /** @var array{mine: string, theirs: string, nobodys: string}|array{} */
    private array $scopes = [];

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
    }

    protected function tearDown(): void
    {
        $this->removeThePlanted();

        foreach ($this->scopes as $scope) {
            $this->owner()->delete('dek_keystore', ['encryption_scope_id' => $scope]);
        }

        parent::tearDown();
    }

    #[Test]
    public function thePruneRemovesTheExpiredRowsOfEverybody(): void
    {
        $rows = $this->plantOneOfEach(['occurred_on' => self::ANCIENT]);
        $evidence = $this->plantOneOfEach(['occurred_on' => self::ANCIENT, 'action' => 'GDPR_SUBJECT_ERASED']);
        $thresholds = (new AuditRetentionPolicy(90, 365))->thresholdsAt(new DateTimeImmutable('1992-01-01T00:00:00Z'));

        $this->assertSame(3, $this->service(AuditLogPruner::class)->prune(...$thresholds));

        $gone = \array_fill_keys(['mine', 'theirs', 'nobodys'], false);
        $this->assertSame($gone, $this->columnOf($rows, 'id'));
        $this->assertSame($evidence, $this->columnOf($evidence, 'id'), 'the evidence of an erasure stays');
    }

    #[Test]
    public function theReconcilerFindsTheEvidenceOfAnErasureWhoeverHoldsIt(): void
    {
        $scopes = [
            'mine' => 'sweep-test:' . Uuid::generate(),
            'theirs' => 'sweep-test:' . Uuid::generate(),
            'nobodys' => 'sweep-test:' . Uuid::generate(),
        ];
        $this->scopes = $scopes;

        foreach ($scopes as $scope) {
            $this->owner()->executeStatement(
                'INSERT INTO dek_keystore (encryption_scope_id, wrapped_dek, kek_version, created_at, '
                . "destroyed_at, destroy_reason) VALUES (?, NULL, 1, now(), now(), 'erasure')",
                [$scope],
            );
        }

        $unreconciled = fn (): array => \array_values(\array_intersect(
            $scopes,
            $this->service(SubjectErasureReconciler::class)->unreconciledScopes(),
        ));
        $this->assertCount(3, $unreconciled(), 'the premise: no scope has its evidence yet');

        foreach ($this->plantOneOfEach(['action' => 'GDPR_SUBJECT_ERASED']) as $holder => $id) {
            $this->owner()->update(
                'audit_log',
                ['metadata' => \json_encode(['encryption_scope_id' => $scopes[$holder]], JSON_THROW_ON_ERROR)],
                ['id' => $id],
            );
        }

        $this->assertSame([], $unreconciled());
    }

    #[Test]
    public function aPersonStillNamedIsReportedWhoeverHoldsTheRow(): void
    {
        $type = 'SweepTest';
        $rows = $this->plantOneOfEach(['resource_type' => $type]);
        $people = [];

        foreach ($rows as $id) {
            $people[] = Uuid::generate();
            $this->owner()->update('audit_log', ['resource_id' => \end($people)], ['id' => $id]);
        }

        \sort($people);
        $this->assertSame(
            $people,
            [...$this->service(PersonResourceReferences::class)->unerasedIdsOfType($type)],
        );
    }

    /** One answer for every organization, on each axis; what is of none, or already erased, is in neither. */
    #[Test]
    public function thePeopleEachOrganizationNamesAreReadOnBothAxes(): void
    {
        [$subject, $actor, $erased] = [Uuid::generate(), Uuid::generate(), Uuid::generate()];
        $ofActor = ['actor_type' => 'user', 'actor_id' => $actor];
        $this->plantOneOfEach([...$ofActor, 'resource_type' => 'SweepTest', 'resource_id' => $subject]);
        $this->plantOneOfEach([...$ofActor, 'resource_type' => 'AnotherSweepTest', 'resource_id' => $subject]);
        $this->plantOneOfEach(['resource_type' => 'NotAPerson', 'resource_id' => Uuid::generate()]);
        $this->plantOneOfEach([
            'actor_type' => 'user',
            'actor_id' => $erased,
            'actor_erased' => 'true',
            'resource_type' => 'SweepTest',
            'resource_id' => $erased,
            'resource_erased' => 'true',
        ]);

        $people = $this->service(PeopleNamedByOrganization::class);
        $organizations = [FixedTenantContext::ORGANIZATION_ID, FixedTenantContext::OTHER_ORGANIZATION_ID];

        $asResource = $people->asResource(['SweepTest', 'AnotherSweepTest']);
        \ksort($asResource);
        $this->assertSame(\array_fill_keys($organizations, [$subject]), $asResource);

        foreach ($organizations as $organizationId) {
            $named = $people->asActor()[$organizationId] ?? [];
            $this->assertCount(1, \array_keys($named, $actor, true));
            $this->assertNotContains($erased, $named);
        }
    }

    #[Test]
    public function anErasedRowThatKeptItsCorrelationIsCountedWhoeverHoldsIt(): void
    {
        $entries = $this->service(CorrelatedErasureEntries::class);
        $before = $entries->auditRows();

        $this->plantOneOfEach(['resource_erased' => 'true']);

        $this->assertSame($before + 3, $entries->auditRows());
    }
}
