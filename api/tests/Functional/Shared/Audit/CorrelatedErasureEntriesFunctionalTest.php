<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Shared\Audit;

use Doctrine\DBAL\Connection;
use Erpify\Shared\Audit\Infrastructure\Persistence\DbalCorrelatedErasureEntries;
use Erpify\Shared\Event\Domain\StoredUncorrelated;
use Erpify\Shared\Uuid\Domain\Uuid;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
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
    private const string PSEUDONYM = '0190f200-0000-7000-8000-00000000cc02';

    private const string CORRELATED = '{"correlation_id": "0190f200-0000-7000-8000-00000000cc01"}';

    /**
     * @param array<string, bool|string|null> $row
     */
    #[Test]
    #[DataProvider('provideItCountsExactlyTheErasedRowsThatKeptACorrelationIdCases')]
    public function itCountsExactlyTheErasedRowsThatKeptACorrelationId(array $row, int $expected): void
    {
        self::bootKernel();

        $connection = self::getContainer()->get('doctrine.dbal.sweep_connection');
        $this->assertInstanceOf(Connection::class, $connection);
        $entries = new DbalCorrelatedErasureEntries($connection);
        $connection->beginTransaction();

        try {
            $before = $entries->auditRows();
            $this->seed($connection, [...self::ordinaryRow(), ...$row]);

            $this->assertSame($expected, $entries->auditRows() - $before);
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
     * @param array<string, string> $event
     */
    #[Test]
    #[DataProvider('provideItCountsTheEventRowsAnErasureLeavesUncorrelatedCases')]
    public function itCountsTheEventRowsAnErasureLeavesUncorrelated(array $event, int $expected): void
    {
        self::bootKernel();

        $connection = self::getContainer()->get('doctrine.dbal.sweep_connection');
        $this->assertInstanceOf(Connection::class, $connection);
        $entries = new DbalCorrelatedErasureEntries($connection);
        $connection->beginTransaction();

        try {
            $before = $entries->eventRows();
            $connection->executeStatement(
                'INSERT INTO audit_log (id, level, action, actor_type, metadata, occurred_on) '
                . "VALUES (CAST(:id AS UUID), 'security', 'GDPR_ERASURE_EXECUTED', 'system', "
                . "jsonb_build_object('anonymized_actor_id', CAST(:pseudonym AS TEXT)), NOW())",
                ['id' => Uuid::generate(), 'pseudonym' => self::PSEUDONYM],
            );
            $connection->executeStatement(
                'INSERT INTO event_store (event_id, aggregate_id, aggregate_type, aggregate_version, event_name, '
                . 'event_version, payload, metadata, occurred_on, recorded_on) VALUES (CAST(:event_id AS UUID), '
                . "CAST(:aggregate_id AS UUID), 'Iam.Session', 1, :event_name, 1, CAST(:payload AS JSONB), "
                . 'CAST(:metadata AS JSONB), NOW(), NOW())',
                [
                    'event_id' => Uuid::generate(),
                    'aggregate_id' => Uuid::generate(),
                    'event_name' => 'erpify.test.correlated',
                    'payload' => '{}',
                    'metadata' => self::CORRELATED,
                    ...$event,
                ],
            );

            $this->assertSame($expected, $entries->eventRows() - $before);
        } finally {
            $connection->rollBack();
        }
    }

    /**
     * @return iterable<string, array{array<string, string>, int}>
     */
    public static function provideItCountsTheEventRowsAnErasureLeavesUncorrelatedCases(): iterable
    {
        $named = \sprintf('{"userId": "%s"}', self::PSEUDONYM);
        $release = 'erpify.shared.image.deletion_requested';

        yield 'about a pseudonym' => [['aggregate_id' => self::PSEUDONYM], 1];
        yield 'about a pseudonym, which stands in its place' => [
            ['aggregate_id' => self::PSEUDONYM, 'metadata' => \sprintf('{"correlation_id": "%s"}', self::PSEUDONYM)],
            0,
        ];
        yield 'about a pseudonym, cleared' => [['aggregate_id' => self::PSEUDONYM, 'metadata' => '{}'], 0];
        yield 'naming a pseudonym in its payload' => [['payload' => $named], 1];
        yield 'naming it on two axes counts once' => [['aggregate_id' => self::PSEUDONYM, 'payload' => $named], 1];
        yield 'an event declared uncorrelated' => [['event_name' => $release], 1];
        yield 'an event declared uncorrelated, cleared' => [['event_name' => $release, 'metadata' => '{}'], 0];
        yield 'an event naming nobody erased' => [[], 0];
    }

    #[Test]
    public function itWatchesEveryEventDeclaredUncorrelated(): void
    {
        $declared = [];
        $source = \dirname(__DIR__, 4) . '/src';

        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($source)) as $file) {
            if ('php' !== $file->getExtension()) {
                continue;
            }

            $class = 'Erpify\\' . \strtr(\substr($file->getPathname(), \strlen($source) + 1, -4), '/', '\\');

            $code = (string) \file_get_contents($file->getPathname());

            if (\str_contains($code, 'StoredUncorrelated') && \is_subclass_of($class, StoredUncorrelated::class)) {
                $declared[] = $class;
            }
        }

        $this->assertEqualsCanonicalizing(DbalCorrelatedErasureEntries::UNCORRELATED_EVENTS, $declared);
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
