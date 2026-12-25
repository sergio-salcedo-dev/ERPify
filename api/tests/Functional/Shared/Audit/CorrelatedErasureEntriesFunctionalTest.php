<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Shared\Audit;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Erpify\Shared\Audit\Infrastructure\Persistence\DbalCorrelatedErasureEntries;
use Erpify\Shared\Uuid\Domain\Uuid;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Runs inside a transaction that is always rolled back, and asserts the difference one seeded row makes, so
 * whatever else the shared table holds cannot answer for it.
 *
 * @internal
 */
#[CoversClass(DbalCorrelatedErasureEntries::class)]
final class CorrelatedErasureEntriesFunctionalTest extends KernelTestCase
{
    /**
     * @param array<string, bool|string|null> $row
     */
    #[Test]
    #[DataProvider('provideItCountsExactlyTheErasedRowsThatKeptACorrelationIdCases')]
    public function itCountsExactlyTheErasedRowsThatKeptACorrelationId(array $row, int $expected): void
    {
        self::bootKernel();

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->assertInstanceOf(EntityManagerInterface::class, $entityManager);

        $connection = $entityManager->getConnection();
        $entries = new DbalCorrelatedErasureEntries($connection);
        $connection->beginTransaction();

        try {
            $before = $entries->count();
            $this->seed($connection, [...self::ordinaryRow(), ...$row]);

            $this->assertSame($expected, $entries->count() - $before);
        } finally {
            $connection->rollBack();
        }
    }

    /**
     * @return iterable<string, array{array<string, bool|string|null>, int}>
     */
    public static function provideItCountsExactlyTheErasedRowsThatKeptACorrelationIdCases(): iterable
    {
        $uncorrelated = ['correlation_id' => null];

        yield 'an erased actor' => [['actor_erased' => true], 1];
        yield 'an erased actor, cleared' => [['actor_erased' => true, ...$uncorrelated], 0];
        yield 'an erased resource' => [['resource_erased' => true], 1];
        yield 'an erased resource, cleared' => [['resource_erased' => true, ...$uncorrelated], 0];
        yield 'evidence of the actor pass' => [['action' => 'GDPR_ERASURE_EXECUTED'], 1];
        yield 'evidence of the subject erasure' => [['action' => 'GDPR_SUBJECT_ERASED'], 1];
        yield 'evidence, cleared' => [['action' => 'GDPR_SUBJECT_ERASED', ...$uncorrelated], 0];
        yield 'a system row, which never had an actor' => [[], 0];
    }

    /**
     * @return array<string, bool|string|null>
     */
    private static function ordinaryRow(): array
    {
        return [
            'action' => 'BANK_UPDATED',
            'correlation_id' => '0190f200-0000-7000-8000-00000000cc01',
            'actor_erased' => false,
            'resource_erased' => false,
        ];
    }

    /**
     * @param array<string, bool|string|null> $row
     */
    private function seed(Connection $connection, array $row): void
    {
        $connection->executeStatement(
            'INSERT INTO audit_log '
            . '(id, level, action, actor_type, correlation_id, metadata, actor_erased, resource_erased, occurred_on) '
            . "VALUES (CAST(:id AS UUID), 'security', :action, 'system', CAST(:correlation_id AS UUID), "
            . "CAST('{}' AS JSONB), :actor_erased, :resource_erased, NOW())",
            ['id' => Uuid::generate(), ...$row],
            ['actor_erased' => 'boolean', 'resource_erased' => 'boolean'],
        );
    }
}
