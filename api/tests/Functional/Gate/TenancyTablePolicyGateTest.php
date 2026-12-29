<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Gate;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Support\Database\OwnerConnection;
use Erpify\Tests\Support\TenancyDeclaration;
use Erpify\Tests\Support\TenancyRegistry;
use Erpify\Tests\Support\TenancyTableFacts;
use Erpify\Tests\Support\TenancyTableRules;
use Override;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use ReflectionProperty;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Every table of the migrated test database is classified in `api/.tenancy-table-policy`, and a `tenant-owned`
 * one has the shape isolation stands on. What a green does not prove is listed there.
 *
 * It asks the database rather than Doctrine's metadata, which knows nothing of the raw-DBAL tables. With no
 * database to ask it fails on its first query, which is the intended outcome.
 *
 * @internal
 */
#[CoversNothing]
final class TenancyTablePolicyGateTest extends KernelTestCase
{
    use ResolvesContainerServices;

    private const string TABLES = <<<'SQL'
        SELECT table_name FROM information_schema.tables
        WHERE table_schema = 'public' AND table_type = 'BASE TABLE'
        SQL;

    private const string COLUMNS = <<<'SQL'
        SELECT table_name, column_name, udt_name, is_nullable FROM information_schema.columns
        WHERE table_schema = 'public'
        SQL;

    private const string REFERENCES_ORGANIZATION = <<<'SQL'
        SELECT DISTINCT c.conrelid::regclass::text
        FROM pg_constraint c
        JOIN pg_attribute a ON a.attrelid = c.conrelid AND c.conkey = ARRAY[a.attnum]
        WHERE c.contype = 'f' AND c.confrelid = 'organization'::regclass AND a.attname = 'organization_id'
        SQL;

    /**
     * One row per index: whether it leads with the organization, and whether it is a non-primary unique one that
     * leaves it out of its key: a column it merely `INCLUDE`s is stored and never compared. A partial index covers
     * part of the table, so it does not count as one led by it.
     */
    private const string INDEXES = <<<'SQL'
        SELECT i.indrelid::regclass::text AS table_name, ic.relname AS index_name,
               (lead.attname = 'organization_id' AND i.indpred IS NULL) IS TRUE AS led,
               i.indisunique AND NOT i.indisprimary AND NOT EXISTS (
                   SELECT 1 FROM pg_attribute a
                   WHERE a.attrelid = i.indrelid AND a.attnum = ANY ((i.indkey::int2[])[0:i.indnkeyatts - 1])
                     AND a.attname = 'organization_id'
               ) AS unique_without
        FROM pg_index i
        JOIN pg_class ic ON ic.oid = i.indexrelid
        JOIN pg_namespace n ON n.oid = ic.relnamespace AND n.nspname = 'public'
        LEFT JOIN pg_attribute lead ON lead.attrelid = i.indrelid AND lead.attnum = i.indkey[0]
        ORDER BY 1, 2
        SQL;

    /**
     * The one policy a table may have. A second one is refused with it, because permissive policies are joined with
     * `OR`: whatever it allows is allowed, and the first still reads as if it held.
     */
    private const string HELD_TO_ORGANIZATION = <<<'SQL'
        SELECT c.relname FROM pg_class c
        JOIN pg_policy p ON p.polrelid = c.oid
        WHERE c.relnamespace = 'public'::regnamespace AND c.relrowsecurity AND c.relforcerowsecurity
        GROUP BY c.relname
        HAVING COUNT(*) = 1 AND bool_and(
            p.polpermissive AND p.polcmd = '*' AND p.polroles = '{0}'
            AND pg_get_expr(p.polqual, p.polrelid) = :read
            AND pg_get_expr(p.polwithcheck, p.polrelid) = :written
        )
        SQL;

    /**
     * What answers with every organization's rows although each table holds its policy: it runs as its owner, whom no
     * policy holds. A materialized view cannot run as its reader and has no policy of its own.
     */
    private const string READS_AS_ITS_OWNER = <<<'SQL'
        SELECT 'view ' || c.relname FROM pg_class c
        WHERE c.relnamespace = 'public'::regnamespace AND c.relkind = 'v' AND NOT EXISTS (
            SELECT 1 FROM pg_options_to_table(c.reloptions)
            WHERE option_name = 'security_invoker' AND option_value::boolean
        )
        UNION ALL
        SELECT 'materialized view ' || c.relname FROM pg_class c
        WHERE c.relnamespace = 'public'::regnamespace AND c.relkind = 'm'
        UNION ALL
        SELECT 'function ' || p.proname FROM pg_proc p
        WHERE p.pronamespace = 'public'::regnamespace AND p.prosecdef
        ORDER BY 1
        SQL;

    private const string EXPRESSION = '(organization_id = ( SELECT current_organization() AS current_organization))';

    /** Answers with an error, and not with nothing, to whoever names no organization. */
    private const string REFUSING_EXPRESSION = '(organization_id = ( SELECT required_organization() '
        . 'AS required_organization))';

    /**
     * The policy of a log some rows of which belong to nobody. Such a row is written by a connection that acts for
     * nobody, and read by none. What follows is the one way past the organization: the rows that name a person whose
     * identity is being erased.
     */
    private const string LOG_READ = '(' . self::EXPRESSION . self::OF_THE_ERASED . ')';

    private const string LOG_WRITTEN = '((NOT (organization_id IS DISTINCT FROM ( SELECT current_organization() '
        . 'AS current_organization)))' . self::OF_THE_ERASED . ')';

    private const string OF_THE_ERASED = ' OR (actor_id = ANY (( SELECT people_being_erased() AS people_being_erased)'
        . '::uuid[])) OR (resource_id = ANY (( SELECT people_being_erased() AS people_being_erased)::uuid[]))';

    private EntityManagerInterface $entityManager;

    private Connection $connection;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = $this->service(EntityManagerInterface::class);
        $this->connection = $this->entityManager->getConnection();
    }

    /**
     * The rest is satisfied by a reader that finds nothing, so the sweep proves it reached a raw-DBAL table and
     * read each fact off a table known to have it.
     */
    #[Test]
    public function theSweepReadsTheMigratedSchema(): void
    {
        $facts = $this->facts();

        $this->assertGreaterThanOrEqual(25, \count($facts));
        $this->assertArrayHasKey('dek_keystore', $facts);
        $this->assertArrayHasKey('membership', $facts);
        $this->assertArrayHasKey('bank', $facts);
        $this->assertArrayHasKey('identity_user', $facts);
        $this->assertArrayHasKey('audit_log', $facts);
        $this->assertTrue($facts['membership']->referencesOrganization);
        $this->assertTrue($facts['membership']->hasOrganizationLedIndex);
        $this->assertTrue($facts['bank']->entityFixesOrganization);
        $this->assertTrue($facts['bank']->holdsRowsToOrganization);
        $this->assertFalse($facts['membership']->holdsRowsToOrganization);
        $this->assertNotSame([], $facts['identity_user']->uniquesWithoutOrganization);
        $this->assertFalse($facts['identity_user']->entityFixesOrganization);
        $this->assertNull($facts['dek_keystore']->entityFixesOrganization);
        $this->assertTrue($facts['audit_log']->holdsSharedRows);
        $this->assertFalse($facts['audit_log']->holdsRowsToOrganization);
        $this->assertFalse($facts['bank']->holdsSharedRows);
    }

    #[Test]
    public function everyTableIsClassifiedAndHasTheShapeItsClassPromises(): void
    {
        $violations = TenancyTableRules::violations($this->registry(), $this->facts());

        $this->assertSame([], $violations, \sprintf(
            "api/.tenancy-table-policy and the migrated database disagree. The registry's header says how to "
            . "decide:\n  %s",
            \implode("\n  ", $violations),
        ));
    }

    #[Test]
    public function everyOwedLineNamesAStory(): void
    {
        $this->assertSame([], TenancyRegistry::owedToNobody($this->registry(), TenancyRegistry::storyIds()));
    }

    #[Test]
    public function nothingReadsATableAsItsOwner(): void
    {
        $this->assertSame([], $this->connection->fetchFirstColumn(self::READS_AS_ITS_OWNER), 'A view declares '
            . '`WITH (security_invoker = true)`, a function runs as its caller, and a materialized view is not used.');
    }

    #[Test]
    public function whatReadsATableAsItsOwnerIsFound(): void
    {
        $owner = OwnerConnection::openBeside($this->connection);
        $owner->beginTransaction();

        try {
            foreach (
                [
                    'CREATE VIEW probe_plain AS SELECT * FROM bank',
                    'CREATE VIEW probe_off WITH (security_invoker = false) AS SELECT * FROM bank',
                    'CREATE VIEW probe_held WITH (security_invoker = on) AS SELECT * FROM bank',
                    'CREATE MATERIALIZED VIEW probe_stored AS SELECT * FROM bank',
                    'CREATE FUNCTION probe_definer() RETURNS bigint SECURITY DEFINER LANGUAGE sql '
                        . "AS 'SELECT COUNT(*) FROM bank'",
                    "CREATE FUNCTION probe_invoker() RETURNS bigint LANGUAGE sql AS 'SELECT COUNT(*) FROM bank'",
                ] as $statement
            ) {
                $owner->executeStatement($statement);
            }

            $this->assertSame(
                [
                    'function probe_definer',
                    'materialized view probe_stored',
                    'view probe_off',
                    'view probe_plain',
                ],
                $owner->fetchFirstColumn(self::READS_AS_ITS_OWNER),
            );
        } finally {
            $owner->rollBack();
            $owner->close();
        }
    }

    /**
     * @return array<string, TenancyDeclaration>
     */
    private function registry(): array
    {
        return TenancyRegistry::read(\dirname(__DIR__, 3) . '/.tenancy-table-policy');
    }

    /**
     * @return array<string, TenancyTableFacts>
     */
    private function facts(): array
    {
        $columns = [];

        /** @var array{table_name: string, column_name: string, udt_name: string, is_nullable: string} $row */
        foreach ($this->connection->fetchAllAssociative(self::COLUMNS) as $row) {
            $columns[$row['table_name']][$row['column_name']] = [
                'type' => $row['udt_name'],
                'nullable' => 'YES' === $row['is_nullable'],
            ];
        }

        $led = [];
        $uniques = [];

        /** @var array{table_name: string, index_name: string, led: bool, unique_without: bool} $row */
        foreach ($this->connection->fetchAllAssociative(self::INDEXES) as $row) {
            $led[$row['table_name']] = $row['led'] || ($led[$row['table_name']] ?? false);

            if ($row['unique_without']) {
                $uniques[$row['table_name']][] = $row['index_name'];
            }
        }

        $references = $this->connection->fetchFirstColumn(self::REFERENCES_ORGANIZATION);
        $held = [
            ...$this->heldBy(self::EXPRESSION, self::EXPRESSION),
            ...$this->heldBy(self::REFUSING_EXPRESSION, self::REFUSING_EXPRESSION),
        ];
        $heldAsLogs = $this->heldBy(self::LOG_READ, self::LOG_WRITTEN);
        $entities = $this->organizationFixedByEntity();
        $facts = [];

        /** @var string $table */
        foreach ($this->connection->fetchFirstColumn(self::TABLES) as $table) {
            $facts[$table] = new TenancyTableFacts(
                $columns[$table] ?? [],
                \in_array($table, $references, true),
                $led[$table] ?? false,
                $uniques[$table] ?? [],
                $entities[$table] ?? null,
                \in_array($table, $held, true),
                \in_array($table, $heldAsLogs, true),
            );
        }

        return $facts;
    }

    /**
     * @return list<mixed> the tables whose one policy compares rows read, and rows written, with these expressions
     */
    private function heldBy(string $read, string $written): array
    {
        return $this->connection->fetchFirstColumn(
            self::HELD_TO_ORGANIZATION,
            ['read' => $read, 'written' => $written],
        );
    }

    /**
     * @return array<string, bool> by table, for the tables an entity maps
     */
    private function organizationFixedByEntity(): array
    {
        $fixed = [];

        foreach ($this->entityManager->getMetadataFactory()->getAllMetadata() as $metadata) {
            if ($metadata->isMappedSuperclass) {
                continue;
            }

            $fixed[$metadata->getTableName()] = $metadata->hasField('organizationId')
                && (new ReflectionProperty($metadata->getName(), 'organizationId'))->isReadOnly();
        }

        return $fixed;
    }
}
