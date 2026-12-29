<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Shared\Persistence;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Erpify\Tests\Support\Database\OwnerConnection;
use Erpify\Tests\Support\Persistence\SchemaShape;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * An index the mapping names `*_trgm` is a GIN `gin_trgm_ops` index in the migrated database, and every such
 * index in the database is one the mapping names that way.
 *
 * The mapping cannot say it itself: DBAL models neither an index's access method nor its operator class, so
 * `#[ORM\Index]` declares only the name and the columns and {@see MappedSchemaMatchesMigrationsTest} compares
 * only those. A migration that built the index as a B-tree, or forgot the operator class, would leave every
 * schema check green while each accent-insensitive CONTAINS over the column went back to a sequential scan.
 * The suffix is the declaration of intent, so the universe is derived from the mapping rather than listed.
 *
 * What a green does not prove: that a CONTAINS filter reads a column carrying such an index — that pairing
 * lives in the search field maps, which this does not read — nor that the planner chooses the index.
 *
 * @internal
 */
#[CoversNothing]
final class TrigramIndexSchemaFunctionalTest extends KernelTestCase
{
    private const string SUFFIX = '_trgm';

    #[Test]
    public function everyTrigramIndexTheMappingNamesIsAGinTrigramIndexInTheDatabase(): void
    {
        $declared = $this->declaredTrigramIndexes();
        $migrated = $this->migratedTrigramIndexes($this->connection());

        foreach ($declared as $name => $definition) {
            $this->assertSame($definition, $migrated[$name] ?? null, \sprintf(
                'The mapping declares "%s" as a trigram index, but the migrated database does not hold it as '
                . '`USING gin (<column> gin_trgm_ops)`. Build it that way in the migration — DBAL cannot.',
                $name,
            ));
        }

        $this->assertSame([], \array_keys(\array_diff_key($migrated, $declared)), \sprintf(
            'The database holds a GIN trigram index the mapping does not declare with the "%s" suffix. Declare '
            . 'it on the entity as `#[ORM\Index]` under a name ending in that suffix.',
            self::SUFFIX,
        ));
    }

    /**
     * The tree may declare no such index, so what reads the database is shown one: two empty sets compare equal
     * whether or not anything was read.
     */
    #[Test]
    public function anUndeclaredTrigramIndexInTheDatabaseIsSeen(): void
    {
        $owner = OwnerConnection::beside($this->connection());
        $owner->beginTransaction();

        try {
            $owner->executeStatement('CREATE INDEX probe_name ON bank USING gin (name gin_trgm_ops)');

            $seen = $this->migratedTrigramIndexes($owner);

            $this->assertSame('bank gin name gin_trgm_ops', $seen['probe_name'] ?? null);
        } finally {
            $owner->rollBack();
        }
    }

    /**
     * @return array<string, string> index name => `<table> gin <column> gin_trgm_ops`
     */
    private function declaredTrigramIndexes(): array
    {
        self::bootKernel();
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->assertInstanceOf(EntityManagerInterface::class, $entityManager);
        // The generated schema holds the tables of the entities and those a schema listener declares.
        $schema = (new SchemaTool($entityManager))->getSchemaFromMetadata(
            $entityManager->getMetadataFactory()->getAllMetadata(),
        );

        $declared = [];
        $seen = [];

        foreach ($schema->getTables() as $table) {
            foreach (SchemaShape::indexesOf($table) as $name => $shape) {
                $seen[] = $name;

                if (!\str_ends_with($name, self::SUFFIX)) {
                    continue;
                }

                $this->assertCount(
                    1,
                    $shape['columns'],
                    \sprintf('Trigram index "%s" must cover exactly one column.', $name),
                );
                $declared[$name] = \sprintf(
                    '%s gin %s gin_trgm_ops',
                    $table->getObjectName()->toString(),
                    $shape['columns'][0],
                );
            }
        }

        $this->assertContains('idx_bank_account_organization_holder_name_id', $seen, 'an index of an entity');
        $this->assertContains('audit_log_organization_timeline_idx', $seen, 'an index of a raw table');

        return $declared;
    }

    /**
     * @return array<string, string> index name => `<table> <access method> <column> <operator class>`
     */
    private function migratedTrigramIndexes(Connection $connection): array
    {
        // The first key is spelled by name or, for an expression, by its definition, and a second key is
        // appended, so neither an expression nor an extra column can compare equal to a one-column
        // declaration. Any key under a trigram operator class selects the index, not only the first.
        $rows = $connection->fetchAllKeyValue(
            "SELECT c.relname, t.relname || ' ' || am.amname || ' ' "
            . '|| COALESCE(a.attname, pg_get_indexdef(i.indexrelid, 1, true)) '
            . "|| ' ' || oc.opcname || CASE WHEN i.indnatts > 1 THEN ' +' || (i.indnatts - 1) ELSE '' END "
            . 'FROM pg_index i '
            . 'JOIN pg_class c ON c.oid = i.indexrelid '
            . 'JOIN pg_class t ON t.oid = i.indrelid '
            . 'JOIN pg_am am ON am.oid = c.relam '
            . 'JOIN pg_opclass oc ON oc.oid = i.indclass[0] '
            . 'LEFT JOIN pg_attribute a ON a.attrelid = i.indrelid AND a.attnum = i.indkey[0] '
            . "WHERE c.relname LIKE '%\\_trgm' OR EXISTS (SELECT 1 FROM unnest(i.indclass) AS k(opclass) "
            . "JOIN pg_opclass o ON o.oid = k.opclass WHERE o.opcname IN ('gin_trgm_ops', 'gist_trgm_ops'))",
        );

        $migrated = [];

        foreach ($rows as $name => $definition) {
            $this->assertIsString($name);
            $this->assertIsString($definition);
            $migrated[$name] = $definition;
        }

        return $migrated;
    }

    private function connection(): Connection
    {
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        $this->assertInstanceOf(Connection::class, $connection);

        return $connection;
    }
}
