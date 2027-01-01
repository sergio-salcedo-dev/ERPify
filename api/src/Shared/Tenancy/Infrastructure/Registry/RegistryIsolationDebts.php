<?php

declare(strict_types=1);

namespace Erpify\Shared\Tenancy\Infrastructure\Registry;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Erpify\Shared\Persistence\Infrastructure\Migration\MigrationsNotShipped;
use Erpify\Shared\Persistence\Infrastructure\Migration\PendingMigrations;
use Erpify\Shared\Persistence\Infrastructure\Role\RuntimeRoleInspector;
use Erpify\Shared\Tenancy\Application\IsolationDebts;
use Erpify\Shared\Tenancy\Infrastructure\RowSecurity\RowSecurityPolicies;
use Erpify\Shared\Tenancy\Infrastructure\RowSecurity\TablePolicies;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * {@see IsolationDebts} read from the three tenancy registries this code ships with, and from the database it is
 * connected to.
 *
 * The registries say what the code isolates, and the gates hold them to it before they ship. They cannot say that the
 * database behind this image is the one they were checked against, so it is asked: whether it has the tables they
 * classify and no other, whether those that hold an organization's rows have the policies that keep them apart, whether
 * the connection is one a policy applies to, whether it ran every migration of this code, and whether it refuses an
 * older release, which over several organizations would lose events.
 */
#[AsAlias(IsolationDebts::class)]
final readonly class RegistryIsolationDebts implements IsolationDebts
{
    public const string TABLES = '.tenancy-table-policy';

    /** Each registry and the verdicts it knows. */
    private const array VERDICTS = [
        self::TABLES => ['tenant-owned', 'identity', 'shared-log', 'platform'],
        '.tenant-isolation-policy' => ['tenant-scoped', 'identity-scoped', 'anonymous', 'platform'],
        '.tenant-entry-points' => ['tenant-bound', 'platform'],
    ];

    /** The clause of a log whose rows name an organization. */
    private const string NAMES_AN_ORGANIZATION = '/^\w+ nullable$/';

    private const string TABLES_THERE = <<<'SQL'
        SELECT relname FROM pg_class
        WHERE relnamespace = CAST('public' AS regnamespace) AND relkind IN ('r', 'p')
        ORDER BY relname
        SQL;

    private const string NAMED_ORGANIZATIONS = <<<'SQL'
        SELECT c.relname AS table_name, a.attname AS column_name
        FROM pg_attribute a
        JOIN pg_class c ON c.oid = a.attrelid AND c.relkind IN ('r', 'p')
        WHERE c.relnamespace = CAST('public' AS regnamespace) AND NOT a.attisdropped AND a.attname IN (:columns)
        ORDER BY 1, 2
        SQL;

    /** What stops an older release from moving a projection past events it cannot see. */
    private const string REFUSES_AN_OLDER_RELEASE = <<<'SQL'
        SELECT EXISTS (
            SELECT 1 FROM pg_trigger
            WHERE tgrelid = to_regclass('public.projection_checkpoint')
              AND tgname = 'projection_checkpoint_of_this_release' AND tgenabled IN ('O', 'A')
        )
        SQL;

    public function __construct(
        #[Autowire(param: 'kernel.project_dir')]
        private string $directory,
        private Connection $connection,
        private RuntimeRoleInspector $role,
        private PendingMigrations $migrations,
    ) {
    }

    #[Override]
    public function outstanding(): array
    {
        $debts = [];
        $tables = null;

        foreach (self::VERDICTS as $file => $verdicts) {
            try {
                $declarations = TenancyRegistry::read($this->directory . '/' . $file);
            } catch (UnusableTenancyRegistry $unreadable) {
                $debts[] = \sprintf('%s: %s', $file, $unreadable->getMessage());

                continue;
            }

            if (self::TABLES === $file) {
                $tables = $declarations;
            }

            foreach ($declarations as $key => $declaration) {
                if (!\in_array($declaration->verdict, $verdicts, true)) {
                    $debts[] = \sprintf('%s: %s has the unknown verdict "%s".', $file, $key, $declaration->verdict);
                }
            }
        }

        return [
            ...$debts,
            ...(null === $tables ? [] : [...$this->unheld($tables), ...$this->unexplained($tables)]),
            ...$this->unheldConnection(),
            ...$this->schemaBehind(),
        ];
    }

    /**
     * @param array<string, TenancyDeclaration> $declarations
     *
     * @return list<string>
     */
    private function unheld(array $declarations): array
    {
        /** @var list<string> $there */
        $there = $this->connection->fetchFirstColumn(self::TABLES_THERE);
        $policies = TablePolicies::of($this->connection);
        $debts = [];

        foreach (\array_diff($there, \array_keys($declarations)) as $table) {
            $debts[] = \sprintf('The database has the table %s, which %s does not classify.', $table, self::TABLES);
        }

        foreach ($declarations as $table => $declaration) {
            if (!\in_array($table, $there, true)) {
                $debts[] = \sprintf('%s classifies %s, a table the database does not have.', self::TABLES, $table);
            } elseif (!self::areHeld($declaration, $policies[$table] ?? new RowSecurityPolicies(false, []))) {
                $debts[] = \sprintf('No policy in force holds the rows of %s in the database.', $table);
            }
        }

        return $debts;
    }

    /**
     * A table no policy is asked of may name an organization, and then its line says why nothing holds it.
     *
     * @param array<string, TenancyDeclaration> $declarations
     *
     * @return list<string>
     */
    private function unexplained(array $declarations): array
    {
        /** @var list<array{table_name: string, column_name: string}> $named */
        $named = $this->connection->fetchAllAssociative(
            self::NAMED_ORGANIZATIONS,
            ['columns' => TenancyPolicyClauses::ORGANIZATION_COLUMNS],
            ['columns' => ArrayParameterType::STRING],
        );
        $debts = [];

        foreach ($named as ['table_name' => $table, 'column_name' => $column]) {
            $declaration = $declarations[$table] ?? null;

            if (
                null !== $declaration
                && !self::owesAPolicy($declaration)
                && !\in_array($column, TenancyPolicyClauses::columnsWithoutAPolicy($declaration), true)
            ) {
                $debts[] = \sprintf(
                    'Nothing holds the %s of %s, and %s does not say why.',
                    $column,
                    $table,
                    self::TABLES,
                );
            }
        }

        return $debts;
    }

    private static function owesAPolicy(TenancyDeclaration $declaration): bool
    {
        return 'tenant-owned' === $declaration->verdict || self::isALogOfOrganizations($declaration);
    }

    private static function isALogOfOrganizations(TenancyDeclaration $declaration): bool
    {
        return 'shared-log' === $declaration->verdict && \array_any(
            $declaration->clauses,
            static fn (string $clause): bool => 1 === \preg_match(self::NAMES_AN_ORGANIZATION, $clause),
        );
    }

    /** Whether the rows an organization has there are its own to read and to write, and what holds them says so. */
    private static function areHeld(TenancyDeclaration $declaration, RowSecurityPolicies $policies): bool
    {
        return match (true) {
            'tenant-owned' === $declaration->verdict => self::areAsDeclared($declaration, $policies),
            self::isALogOfOrganizations($declaration) => $policies->holdRowsOfALog(),
            default => true,
        };
    }

    /** A proven key gets past the organization, so the line names each column it does so by, and so do the policies. */
    private static function areAsDeclared(TenancyDeclaration $declaration, RowSecurityPolicies $policies): bool
    {
        $said = TenancyPolicyClauses::of($declaration);

        return $policies->provenKeyColumns() === $said->provenKeyColumns
            && $policies->nobodysKeyColumn() === $said->nobodysKeyColumn
            && ($policies->holdRowsToOrganization() || null !== $said->nobodysKeyColumn);
    }

    /**
     * @return list<string>
     */
    private function unheldConnection(): array
    {
        return \array_map(
            static fn (string $problem): string => \sprintf('No policy applies to a role that %s.', $problem),
            $this->role->problems(),
        );
    }

    /**
     * @return list<string>
     */
    private function schemaBehind(): array
    {
        try {
            $debts = \array_map(
                static fn (string $version): string => \sprintf('The database has not run the migration %s.', $version),
                $this->migrations->versions(),
            );
        } catch (MigrationsNotShipped $notShipped) {
            $debts = [$notShipped->getMessage()];
        }

        if (true !== $this->connection->fetchOne(self::REFUSES_AN_OLDER_RELEASE)) {
            $debts[] = 'The database does not refuse an older release: projection_checkpoint has lost its trigger.';
        }

        return $debts;
    }
}
