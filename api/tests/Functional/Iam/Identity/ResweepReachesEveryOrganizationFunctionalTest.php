<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Identity;

use Doctrine\DBAL\Connection;
use Erpify\Iam\Identity\Application\ResweepErasedSubjects;
use Erpify\Shared\Clock\Domain\SystemClock;
use Erpify\Shared\Event\Infrastructure\Persistence\DbalEventStoreSubjectAnonymiser;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Support\Database\OwnerConnection;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The tick runs in a worker with nobody in context, over events a late writer committed for two organizations and for
 * none. They are committed and counted as the owner: what the application may not see it would count as rewritten.
 *
 * @internal
 */
#[CoversClass(ResweepErasedSubjects::class)]
#[CoversClass(DbalEventStoreSubjectAnonymiser::class)]
final class ResweepReachesEveryOrganizationFunctionalTest extends KernelTestCase
{
    use ResolvesContainerServices;

    private Connection $owner;

    /** @var array{string, string} */
    private array $organizations;

    private string $subjectId;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->owner = OwnerConnection::beside($this->service(Connection::class));
        $this->organizations = [Uuid::generate(), Uuid::generate()];
        $this->subjectId = Uuid::generate();
        $now = SystemClock::now()->format('Y-m-d H:i:s');
        $this->owner->executeStatement('TRUNCATE event_store, identity_erasure_resweep, audit_log');

        foreach ($this->organizations as $organization) {
            $this->owner->executeStatement(
                "INSERT INTO organization (id, name, created_at, updated_at) VALUES (?, 'Resweep', now(), now())",
                [$organization],
            );
        }

        $this->owner->executeStatement(
            'INSERT INTO identity_erasure_resweep (id, subject_id, created_at, updated_at) VALUES (?, ?, ?, ?)',
            [Uuid::generate(), $this->subjectId, $now, $now],
        );
    }

    protected function tearDown(): void
    {
        $this->owner->executeStatement('TRUNCATE event_store, identity_erasure_resweep, audit_log');
        $this->owner->executeStatement('DELETE FROM organization WHERE id IN (?, ?)', $this->organizations);
        parent::tearDown();
    }

    #[Test]
    public function aTickWithNobodyInContextRewritesTheLateEventsOfEveryOrganizationAndOfNone(): void
    {
        $this->plant($this->organizations[0], 'Iam.Invitation', $this->subjectId);
        $this->plant($this->organizations[1], 'Iam.Invitation', $this->subjectId);
        $this->plant($this->organizations[1], 'Backoffice.Bank', Uuid::generate(), ['by' => $this->subjectId]);
        $this->plant(null, 'Iam.Session', Uuid::generate(), ['userId' => $this->subjectId]);
        $this->plant(null, 'Iam.Session', Uuid::generate(), ['userId' => Uuid::generate()]);
        $this->assertSame([4, 5], $this->namingAndAll($this->subjectId));

        $this->assertSame(4, $this->service(ResweepErasedSubjects::class)->resweep());

        $this->assertSame([0, 5], $this->namingAndAll($this->subjectId));
        $pseudonym = $this->owner->fetchOne(
            "SELECT metadata->>'anonymized_actor_id' FROM audit_log WHERE action = 'GDPR_ERASURE_EXECUTED'",
        );
        $this->assertIsString($pseudonym);
        $this->assertSame([4, 5], $this->namingAndAll($pseudonym));
    }

    /**
     * @return list<mixed> how many events name somebody, and how many there are
     */
    private function namingAndAll(string $id): array
    {
        return $this->owner->fetchNumeric(
            'SELECT COUNT(*) FILTER (WHERE to_jsonb(e)::text ILIKE ?), COUNT(*) FROM event_store e',
            ['%' . $id . '%'],
        ) ?: [];
    }

    /**
     * @param array<string, string> $payload
     */
    private function plant(?string $organizationId, string $type, string $aggregateId, array $payload = []): void
    {
        $this->owner->executeStatement(
            'INSERT INTO event_store (event_id, aggregate_id, aggregate_type, aggregate_version, event_name, '
            . "payload, metadata, tenant_id, occurred_on, recorded_on) VALUES (?, ?, ?, 1, 'probe.late', ?, '{}', ?, "
            . 'now(), now())',
            [
                Uuid::generate(),
                $aggregateId,
                $type,
                \json_encode((object) $payload, JSON_THROW_ON_ERROR),
                $organizationId,
            ],
        );
    }
}
