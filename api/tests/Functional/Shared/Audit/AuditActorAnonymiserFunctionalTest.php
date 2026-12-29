<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Shared\Audit;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Erpify\Shared\Audit\Application\ActorAnonymisationResult;
use Erpify\Shared\Audit\Application\AuditLogEntry;
use Erpify\Shared\Audit\Domain\ActorContext;
use Erpify\Shared\Audit\Domain\AuditLevel;
use Erpify\Shared\Audit\Domain\AuditProvenance;
use Erpify\Shared\Audit\Domain\AuditResource;
use Erpify\Shared\Audit\Infrastructure\Persistence\DbalAuditActorAnonymiser;
use Erpify\Shared\Audit\Infrastructure\Persistence\DbalAuditLogWriter;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Functional\ResolvesRowSecurity;
use Erpify\Tests\Functional\SeatsAnOrganization;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use UnexpectedValueException;

/**
 * End-to-end lock for the GDPR erasure against a real Postgres: a subject's rows are all rewritten with a
 * single fresh actor id and redacted `ip`/`user_agent`, every other actor's rows are untouched, no row is
 * deleted, and a re-run with the original id is a no-op (idempotent).
 *
 * Runs inside a transaction that is always rolled back, so the UPDATEs never escape the test; rows are
 * addressed by their minted id, immune to other rows in the shared table.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
#[CoversClass(DbalAuditActorAnonymiser::class)]
#[CoversClass(ActorAnonymisationResult::class)]
final class AuditActorAnonymiserFunctionalTest extends KernelTestCase
{
    use ResolvesRowSecurity;
    use SeatsAnOrganization;

    private const string CLIENT_IP = '203.0.113.7';

    private const string SENTINEL = '[REDACTED]';

    public function testItAnonymisesOneSubjectAndLeavesEveryOtherRowIntact(): void
    {
        $this->inRolledBackTransaction(function (Connection $connection): void {
            $writer = new DbalAuditLogWriter($connection);
            $occurredOn = new DateTimeImmutable('2026-06-25T00:00:00+00:00');

            $subjectId = Uuid::generate();
            $subjectRowA = $this->seedForActor($writer, ActorContext::forUser($subjectId), $occurredOn);
            $subjectRowB = $this->seedForActor($writer, ActorContext::forUser($subjectId), $occurredOn);
            $otherId = Uuid::generate();
            $otherRow = $this->seedForActor($writer, ActorContext::forUser($otherId), $occurredOn);
            $anonymousRow = $this->seedForActor($writer, ActorContext::anonymous(), $occurredOn);

            $anonymiser = new DbalAuditActorAnonymiser($connection, $this->rowSecurity());

            $this->assertSame(2, $anonymiser->countFor($subjectId), 'two rows attributed to the subject');

            $trailBefore = $this->survivingTrail($connection, $subjectRowA);

            $result = $anonymiser->anonymise($subjectId);

            $this->assertSame(2, $result->affectedRows);
            $this->assertTrue(Uuid::isValid($result->pseudonym));
            $this->assertNotSame($subjectId, $result->pseudonym, 'the original id is gone');

            // Both subject rows now carry the SAME new pseudonym (trail stays correlated) and redacted PII.
            foreach ([$subjectRowA, $subjectRowB] as $id) {
                $row = $this->rowById($connection, $id);
                $this->assertSame($result->pseudonym, $row['actor_id'], 'rewritten to the shared pseudonym');
                $this->assertSame(self::SENTINEL, $row['ip']);
                $this->assertSame(self::SENTINEL, $row['user_agent']);
                $this->assertTrue($this->isErased($row['actor_erased']), 'the GDPR-erasure flag is materialised');
                $this->assertNull(
                    $row['correlation_id'],
                    'the id that joins this row to the logs of its request is gone with the actor',
                );
            }

            // The erasure rewrites only actor_id/ip/user_agent/correlation_id — the security trail (action,
            // level, occurred_on, resource, metadata) must be byte-for-byte untouched.
            $this->assertSame(
                $trailBefore,
                $this->survivingTrail($connection, $subjectRowA),
                'the security trail survives the erasure untouched',
            );

            // Other actor untouched, anonymous row still anonymous, and nothing was deleted.
            $other = $this->rowById($connection, $otherRow);
            $this->assertSame($otherId, $other['actor_id']);
            $this->assertSame(self::CLIENT_IP, $other['ip']);
            $this->assertFalse($this->isErased($other['actor_erased']), 'a different actor stays not-erased');
            $this->assertNotNull($other['correlation_id'], "another actor's row keeps its pivot");

            $anonymous = $this->rowById($connection, $anonymousRow);
            $this->assertNull($anonymous['actor_id'], 'anonymous row untouched');
            $this->assertFalse($this->isErased($anonymous['actor_erased']), 'anonymous row stays not-erased');
            $this->assertNotNull($anonymous['correlation_id'], 'an anonymous row keeps its pivot');

            // Idempotent: a re-run with the original id matches nothing.
            $this->assertSame(0, $anonymiser->anonymise($subjectId)->affectedRows);
        });
    }

    #[Test]
    public function itLeavesTheResourceColumnsToTheirOwnAnonymiser(): void
    {
        $this->inRolledBackTransaction(function (Connection $connection): void {
            $subject = Uuid::generate();
            $writer = new DbalAuditLogWriter($connection);

            // The subject acted on themselves: both axes name one person. The actor pass must move ONLY its
            // own column — the resource axis belongs to the owning context's erasure, not to this one.
            $entry = AuditLogEntry::create(
                'USER_ROLES_CHANGED',
                AuditLevel::SECURITY,
                new AuditProvenance(
                    ActorContext::forUser($subject),
                    Uuid::generate(),
                    new DateTimeImmutable('2026-07-02T09:00:00+00:00'),
                    self::CLIENT_IP,
                    'Mozilla/5.0',
                ),
                AuditResource::of('User', $subject),
                [],
            );
            $writer->write($entry);

            (new DbalAuditActorAnonymiser($connection, $this->rowSecurity()))->anonymise($subject);

            $row = $connection->fetchAssociative(
                'SELECT actor_id, resource_id FROM audit_log WHERE id = :id',
                ['id' => $entry->id],
            );
            $this->assertIsArray($row);
            /** @phpstan-var array{actor_id: mixed, resource_id: mixed} $row */
            $this->assertNotSame($subject, $row['actor_id'], 'the actor axis is anonymised');
            $this->assertSame($subject, $row['resource_id'], 'the resource axis is untouched by this pass');
        });
    }

    private function seedForActor(
        DbalAuditLogWriter $writer,
        ActorContext $actor,
        DateTimeImmutable $occurredOn,
    ): string {
        $entry = AuditLogEntry::create(
            'BANK_ACCOUNTS_VIEWED',
            AuditLevel::ACTIVITY,
            new AuditProvenance(
                $actor,
                Uuid::generate(),
                $occurredOn,
                self::CLIENT_IP,
                'Mozilla/5.0',
            ),
            null,
            [],
        );
        $writer->write($entry);

        return $entry->id;
    }

    /**
     * @return array{actor_id: mixed, ip: mixed, user_agent: mixed, actor_erased: mixed, correlation_id: mixed}
     */
    private function rowById(Connection $connection, string $id): array
    {
        $row = $connection->fetchAssociative(
            'SELECT actor_id, ip, user_agent, actor_erased, correlation_id FROM audit_log WHERE id = :id',
            ['id' => $id],
        );
        $this->assertIsArray($row);

        return [
            'actor_id' => $row['actor_id'] ?? null,
            'ip' => $row['ip'] ?? null,
            'user_agent' => $row['user_agent'] ?? null,
            'actor_erased' => $row['actor_erased'] ?? null,
            'correlation_id' => $row['correlation_id'] ?? null,
        ];
    }

    /**
     * Postgres hands a boolean back as the wire-protocol `t`/`f` on a raw DBAL fetch (no Doctrine type
     * conversion), so map the stored form rather than casting truthiness — and raise on an unexpected
     * value rather than letting a corrupt cell read as not-erased, the dangerous direction for a GDPR
     * flag. This mirrors the production read path's fail-loud contract (`requiredBool`).
     */
    private function isErased(mixed $value): bool
    {
        return match ($value) {
            true, 't', '1', 1 => true,
            false, 'f', '0', 0 => false,
            default => throw new UnexpectedValueException('audit_log.actor_erased must be a boolean.'),
        };
    }

    /**
     * The columns the erasure must leave untouched, for an exact before/after comparison.
     *
     * @return array<string, mixed>
     */
    private function survivingTrail(Connection $connection, string $id): array
    {
        $row = $connection->fetchAssociative(
            'SELECT action, level, occurred_on, resource_type, resource_id, metadata '
            . 'FROM audit_log WHERE id = :id',
            ['id' => $id],
        );
        $this->assertIsArray($row);

        return $row;
    }

    private function inRolledBackTransaction(callable $body): void
    {
        self::bootKernel();

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->assertInstanceOf(EntityManagerInterface::class, $entityManager);

        $connection = $entityManager->getConnection();
        $connection->beginTransaction();
        $this->enterOrganization();

        try {
            $body($connection);
        } finally {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
        }
    }
}
