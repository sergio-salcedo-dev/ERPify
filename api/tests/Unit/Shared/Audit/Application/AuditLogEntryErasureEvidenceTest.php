<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Shared\Audit\Application;

use DateTimeImmutable;
use Erpify\Shared\Audit\Application\AuditLogEntry;
use Erpify\Shared\Audit\Domain\ActorContext;
use Erpify\Shared\Audit\Domain\AuditErasureEvidence;
use Erpify\Shared\Audit\Domain\AuditLevel;
use Erpify\Shared\Audit\Domain\AuditProvenance;
use Erpify\Shared\Uuid\Domain\Uuid;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(AuditErasureEvidence::class)]
#[CoversClass(AuditLogEntry::class)]
#[CoversClass(AuditProvenance::class)]
final class AuditLogEntryErasureEvidenceTest extends TestCase
{
    #[DataProvider('provideErasureEvidenceIsStoredWithoutACorrelationIdCases')]
    public function testErasureEvidenceIsStoredWithoutACorrelationId(string $action): void
    {
        $actor = ActorContext::forUser(Uuid::generate());
        $occurredOn = new DateTimeImmutable('2026-01-01T00:00:00+00:00');

        $entry = AuditLogEntry::create(
            $action,
            AuditLevel::SECURITY,
            new AuditProvenance($actor, Uuid::generate(), $occurredOn, '203.0.113.7', 'Mozilla/5.0'),
        );

        $this->assertNull($entry->provenance->correlationId);
        $this->assertSame($actor, $entry->provenance->actor);
        $this->assertSame($occurredOn, $entry->provenance->occurredOn);
        $this->assertSame('203.0.113.7', $entry->provenance->ip);
        $this->assertSame('Mozilla/5.0', $entry->provenance->userAgent);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideErasureEvidenceIsStoredWithoutACorrelationIdCases(): iterable
    {
        foreach (AuditErasureEvidence::ACTIONS as $action) {
            yield $action => [$action];
        }

        yield 'padded, as a caller may spell it' => [' ' . AuditErasureEvidence::SUBJECT_ERASED . ' '];
    }

    public function testAnyOtherActionKeepsItsCorrelationId(): void
    {
        $correlationId = Uuid::generate();

        $entry = AuditLogEntry::create(
            'BANK_UPDATED',
            AuditLevel::CHANGE,
            new AuditProvenance(
                ActorContext::forUser(Uuid::generate()),
                $correlationId,
                new DateTimeImmutable('2026-01-01T00:00:00+00:00'),
            ),
        );

        $this->assertSame($correlationId, $entry->provenance->correlationId);
    }
}
