<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Gate;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Support\Database\OwnerConnection;
use Erpify\Tests\Support\RowSecurityPolicies;
use Erpify\Tests\Support\TenancyDeclaration;
use Erpify\Tests\Support\TenancyRegistry;
use Erpify\Tests\Support\TenancyTableFacts;
use Erpify\Tests\Support\TenancyTableRules;
use Override;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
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
        WHERE c.contype = 'f' AND c.confrelid = 'organization'::regclass
          AND a.attname IN ('organization_id', 'tenant_id')
        SQL;

    /**
     * One row per index: whether it leads with the organization, and whether it is a non-primary unique one that
     * leaves it out of its key: a column it merely `INCLUDE`s is stored and never compared. A partial index covers
     * part of the table, so it does not count as one led by it.
     */
    private const string INDEXES = <<<'SQL'
        SELECT i.indrelid::regclass::text AS table_name, ic.relname AS index_name,
               (lead.attname IN ('organization_id', 'tenant_id') AND i.indpred IS NULL) IS TRUE AS led,
               i.indisunique AND NOT i.indisprimary AND NOT EXISTS (
                   SELECT 1 FROM pg_attribute a
                   WHERE a.attrelid = i.indrelid AND a.attnum = ANY ((i.indkey::int2[])[0:i.indnkeyatts - 1])
                     AND a.attname IN ('organization_id', 'tenant_id')
               ) AS unique_without
        FROM pg_index i
        JOIN pg_class ic ON ic.oid = i.indexrelid
        JOIN pg_namespace n ON n.oid = ic.relnamespace AND n.nspname = 'public'
        LEFT JOIN pg_attribute lead ON lead.attrelid = i.indrelid AND lead.attnum = i.indkey[0]
        ORDER BY 1, 2
        SQL;

    private const string POLICIES = <<<'SQL'
        SELECT c.relname, c.relrowsecurity AND c.relforcerowsecurity AS forced, p.polpermissive AS permissive,
               p.polcmd AS command, p.polroles::text AS roles, pg_get_expr(p.polqual, p.polrelid) AS "using",
               pg_get_expr(p.polwithcheck, p.polrelid) AS "check"
        FROM pg_class c
        JOIN pg_policy p ON p.polrelid = c.oid
        WHERE c.relnamespace = 'public'::regnamespace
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
        $this->assertTrue($facts['membership']->holdsRowsToOrganization);
        $this->assertSame(['user_id'], $facts['membership']->provenKeyColumns);
        $this->assertNotSame([], $facts['identity_user']->uniquesWithoutOrganization);
        $this->assertFalse($facts['identity_user']->entityFixesOrganization);
        $this->assertNull($facts['dek_keystore']->entityFixesOrganization);
        $this->assertTrue($facts['audit_log']->holdsSharedRows);
        $this->assertArrayHasKey('event_store', $facts);
        $this->assertTrue($facts['event_store']->holdsSharedRows);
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
        $this->andUndone(function (Connection $owner): void {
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
        });
    }

    /** What each way of widening the read arm does to a table whose line stays as it is. */
    #[DataProvider('provideAWiderReadArmIsNotOneCases')]
    #[Test]
    public function aWiderReadArmIsNotOne(string $statement): void
    {
        $this->andUndone(function (Connection $owner) use ($statement): void {
            $this->assertTrue($this->isHeld($owner, 'membership'));
            $owner->executeStatement('DROP POLICY membership_proven_key ON membership');
            $this->assertTrue($this->isHeld($owner, 'membership'));

            foreach (\explode(';', $statement) as $one) {
                $owner->executeStatement($one);
            }

            $this->assertFalse($this->isHeld($owner, 'membership'));
        });
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideAWiderReadArmIsNotOneCases(): iterable
    {
        $arm = 'CREATE POLICY arm ON membership FOR SELECT USING (user_id = (SELECT proven_key()))';

        yield 'for every command' => [
            'CREATE POLICY arm ON membership USING (user_id = (SELECT proven_key())) WITH CHECK (false)',
        ];
        yield 'for every command, with no check' => [\str_replace(' FOR SELECT', '', $arm)];
        yield 'for update' => [\str_replace('SELECT USING', 'UPDATE USING', $arm)];
        yield 'for insert' => [
            'CREATE POLICY arm ON membership FOR INSERT WITH CHECK (user_id = (SELECT proven_key()))',
        ];
        yield 'for one role' => [\str_replace(' USING', ' TO CURRENT_USER USING', $arm)];
        yield 'of another expression' => [\str_replace('USING (', 'USING (true OR ', $arm)];
        yield 'beside another' => [$arm . ';' . \str_replace('arm', 'second', $arm)];
        yield 'beside a third' => [$arm . '; CREATE POLICY third ON membership FOR DELETE USING (true)'];
        yield 'instead of the first' => [$arm . '; DROP POLICY membership_organization ON membership'];
        yield 'over a table not forced' => [$arm . '; ALTER TABLE membership NO FORCE ROW LEVEL SECURITY'];
    }

    /** A key is proven with nobody in context, whom the policy of these tables answers with an error. */
    #[Test]
    public function aTableThatRefusesNobodyHasNoReadArm(): void
    {
        $this->andUndone(function (Connection $owner): void {
            $this->assertTrue($this->isHeld($owner, 'document'));
            $owner->executeStatement(
                'CREATE POLICY arm ON document FOR SELECT USING (uploader_id = (SELECT proven_key()))',
            );
            $this->assertFalse($this->isHeld($owner, 'document'));
        });
    }

    /**
     * What each way of loosening the two policies of a table with rows of nobody does to its line.
     *
     * @param 'image_organization'|'image_proven_key' $policy
     */
    #[DataProvider('provideALooserPolicyOverRowsOfNobodyIsNotOneCases')]
    #[Test]
    public function aLooserPolicyOverRowsOfNobodyIsNotOne(string $policy, string $was, string $becomes): void
    {
        $policies = [
            'image_organization' => 'USING (organization_id = (SELECT required_organization())) '
                . 'WITH CHECK (organization_id IS NOT DISTINCT FROM (SELECT current_organization()))',
            'image_proven_key' => 'FOR SELECT USING (organization_id IS NULL AND id = (SELECT proven_key()))',
        ];

        $this->andUndone(function (Connection $owner) use ($policies, $policy, $was, $becomes): void {
            foreach ([$policies[$policy], \str_replace($was, $becomes, $policies[$policy])] as $turn => $body) {
                $owner->executeStatement(\sprintf('DROP POLICY %s ON image', $policy));
                $owner->executeStatement(\sprintf('CREATE POLICY %s ON image %s', $policy, $body));

                $this->assertSame(
                    0 === $turn ? 'id' : null,
                    (self::policies($owner)['image'] ?? null)?->nobodysKeyColumn(),
                    $body,
                );
            }

            $this->assertFalse($this->isHeld($owner, 'image'), 'nor is it a table with no such rows');
        });
    }

    /**
     * @return iterable<string, array{'image_organization'|'image_proven_key', string, string}>
     */
    public static function provideALooserPolicyOverRowsOfNobodyIsNotOneCases(): iterable
    {
        yield 'a write that may forget the organization' => [
            'image_organization', 'IS NOT DISTINCT FROM', 'IS NULL OR organization_id =',
        ];
        yield 'rows of nobody beside those of the organization' => [
            'image_organization', 'USING (', 'USING (organization_id IS NULL OR ',
        ];
        yield 'the row of an organization, by its key' => ['image_proven_key', 'organization_id IS NULL AND ', ''];
        yield 'every row of nobody' => ['image_proven_key', ' AND id = (SELECT proven_key())', ''];
        yield 'a write by the key' => ['image_proven_key', 'FOR SELECT ', ''];
    }

    /**
     * Runs work on the schema as its owner, and takes back whatever it did.
     *
     * @param callable(Connection): void $work
     */
    private function andUndone(callable $work): void
    {
        $owner = OwnerConnection::openBeside($this->connection);
        $owner->beginTransaction();

        try {
            $work($owner);
        } finally {
            $owner->rollBack();
            $owner->close();
        }
    }

    /** What each way of widening the policies of the event log does to a table whose line stays as it is. */
    #[DataProvider('provideAWiderEventLogIsNotOneCases')]
    #[Test]
    public function aWiderEventLogIsNotOne(string $statement): void
    {
        $owner = OwnerConnection::openBeside($this->connection);
        $owner->beginTransaction();

        try {
            $this->assertTrue($this->isTheEventLog($owner));
            $owner->executeStatement($statement);
            $this->assertFalse($this->isTheEventLog($owner));
        } finally {
            $owner->rollBack();
            $owner->close();
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideAWiderEventLogIsNotOneCases(): iterable
    {
        yield 'a fourth policy' => ['CREATE POLICY more ON event_store FOR DELETE USING (true)'];
        yield 'a second one for reading' => ['CREATE POLICY more ON event_store FOR SELECT USING (true)'];
        yield 'one for every command' => ['CREATE POLICY more ON event_store USING (true)'];
        yield 'a read of nobody' => ['ALTER POLICY event_store_read ON event_store USING (tenant_id IS NULL)'];
        yield 'an append for anybody' => ['ALTER POLICY event_store_append ON event_store WITH CHECK (true)'];
        yield 'a rewrite for anybody' => ['ALTER POLICY event_store_erasure ON event_store USING (true)'];
        yield 'a rewrite that writes anything' => [
            'ALTER POLICY event_store_erasure ON event_store WITH CHECK (true)',
        ];
        yield 'one role alone' => ['ALTER POLICY event_store_read ON event_store TO CURRENT_USER'];
        yield 'one that is gone' => ['DROP POLICY event_store_erasure ON event_store'];
        yield 'not forced' => ['ALTER TABLE event_store NO FORCE ROW LEVEL SECURITY'];
    }

    private function isTheEventLog(Connection $connection): bool
    {
        $policies = self::policies($connection);
        $this->assertArrayHasKey('event_store', $policies);

        return $policies['event_store']->holdRowsOfALog();
    }

    private function isHeld(Connection $connection, string $table): bool
    {
        return (self::policies($connection)[$table] ?? null)?->holdRowsToOrganization() ?? false;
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
        $policies = self::policies($this->connection);
        $entities = $this->organizationFixedByEntity();
        $facts = [];

        /** @var string $table */
        foreach ($this->connection->fetchFirstColumn(self::TABLES) as $table) {
            $held = $policies[$table] ?? null;
            $facts[$table] = new TenancyTableFacts(
                $columns[$table] ?? [],
                \in_array($table, $references, true),
                $led[$table] ?? false,
                $uniques[$table] ?? [],
                $entities[$table] ?? null,
                true === $held?->holdRowsToOrganization(),
                true === $held?->holdRowsOfALog(),
                $held?->provenKeyColumns() ?? [],
                $held?->nobodysKeyColumn(),
            );
        }

        return $facts;
    }

    /**
     * @return array<string, RowSecurityPolicies> by table, for the tables that have one
     */
    private static function policies(Connection $connection): array
    {
        $forced = [];
        $policies = [];
        /**
         * @var list<array{
         *     relname: string, forced: bool, permissive: bool, command: string, roles: string, using: ?string,
         *     check: ?string
         * }> $rows
         */
        $rows = $connection->fetchAllAssociative(self::POLICIES);

        foreach ($rows as $row) {
            $table = $row['relname'];
            $forced[$table] = $row['forced'];
            unset($row['relname'], $row['forced']);
            $policies[$table][] = $row;
        }

        $judged = [];

        foreach ($forced as $table => $isForced) {
            $judged[$table] = new RowSecurityPolicies($isForced, $policies[$table] ?? []);
        }

        return $judged;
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
