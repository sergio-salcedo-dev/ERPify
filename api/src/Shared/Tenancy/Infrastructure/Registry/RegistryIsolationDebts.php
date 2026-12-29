<?php

declare(strict_types=1);

namespace Erpify\Shared\Tenancy\Infrastructure\Registry;

use Doctrine\DBAL\Connection;
use Erpify\Shared\Persistence\Infrastructure\Migration\PendingMigrations;
use Erpify\Shared\Persistence\Infrastructure\Role\RuntimeRoleInspector;
use Erpify\Shared\Tenancy\Application\IsolationDebts;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * {@see IsolationDebts} read from the three tenancy registries this code ships with, and from the database it is
 * connected to.
 *
 * The registries say what the code owes, and the gates hold them to it before they ship. They cannot say that the
 * database behind this image is the one they were checked against, so it is asked: whether it has the tables they
 * classify and no other, whether those that hold an organization's rows have a policy in force, whether the
 * connection is one a policy applies to, whether it ran every migration of this code, and whether it refuses an older
 * release, which over several organizations would lose events.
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

    private const string HELD_TABLES = <<<'SQL'
        SELECT c.relname, c.relrowsecurity AND c.relforcerowsecurity
               AND EXISTS (SELECT 1 FROM pg_policy p WHERE p.polrelid = c.oid)
        FROM pg_class c
        WHERE c.relnamespace = CAST('public' AS regnamespace) AND c.relkind IN ('r', 'p')
        ORDER BY c.relname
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
                } elseif ($declaration->owesSomething()) {
                    $debts[] = \sprintf('%s: %s is not isolated yet.', $file, $key);
                }
            }
        }

        return [
            ...$debts,
            ...(null === $tables ? [] : $this->unheld($tables)),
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
        /** @var array<string, bool> $held */
        $held = $this->connection->fetchAllKeyValue(self::HELD_TABLES);
        $debts = [];

        foreach (\array_keys(\array_diff_key($held, $declarations)) as $table) {
            $debts[] = \sprintf('The database has the table %s, which %s does not classify.', $table, self::TABLES);
        }

        foreach ($declarations as $table => $declaration) {
            if (!isset($held[$table])) {
                $debts[] = \sprintf('%s classifies %s, a table the database does not have.', self::TABLES, $table);
            } elseif (!$held[$table] && self::holdsRowsOfOrganizations($declaration)) {
                $debts[] = \sprintf('No policy in force holds the rows of %s in the database.', $table);
            }
        }

        return $debts;
    }

    private static function holdsRowsOfOrganizations(TenancyDeclaration $declaration): bool
    {
        return 'tenant-owned' === $declaration->verdict
            || ('shared-log' === $declaration->verdict
                && \array_any(
                    $declaration->clauses,
                    static fn (string $clause): bool => 1 === \preg_match(self::NAMES_AN_ORGANIZATION, $clause),
                ));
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
        $debts = \array_map(
            static fn (string $version): string => \sprintf('The database has not run the migration %s.', $version),
            $this->migrations->versions(),
        );

        if (true !== $this->connection->fetchOne(self::REFUSES_AN_OLDER_RELEASE)) {
            $debts[] = 'The database does not refuse an older release: projection_checkpoint has lost its trigger.';
        }

        return $debts;
    }
}
