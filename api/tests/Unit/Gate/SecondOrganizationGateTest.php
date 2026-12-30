<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Gate;

use Erpify\Organization\Organization\Domain\Entity\Organization;
use Erpify\Tests\Support\ApiSourceFiles;
use Erpify\Tests\Support\PhpSource;
use Erpify\Tests\Support\RepositoryRoot;
use FilesystemIterator;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use SplFileInfo;

/**
 * One use case creates organizations, and what it holds is held nowhere else: it refuses a further one while the
 * installation cannot prove that it keeps organizations apart, and it takes the lock under which two organizations
 * cannot end up with one name, which no index of the database repeats. Any other writer of the row goes round
 * both, so it has to be a decision somebody reviews, and it takes the same lock.
 *
 * `ProvisionOrganizationTest` holds the refusals over doubles, `SecondOrganizationFunctionalTest` over the database
 * and `ProvisionOrganizationFunctionalTest` two provisions at once; this gate holds that nothing goes round them.
 *
 * Outside `api/` one seed creates an organization by SQL, for the end-to-end suite, with administrators whose
 * passwords are public. It, and whatever else seeds or empties the database, starts with the guard that refuses any
 * stack but a development one.
 *
 * What seeds organizations under `api/tests`, its fixtures included, is not read, however many it writes: no image
 * holds those files, the suites run over a database of their own, and loading the fixtures is behind that same guard.
 *
 * **What a green does not prove:** that the guard refuses, which is measured by running it; a target that reaches the
 * database by a command none of {@see REWRITES_THE_DATABASE} names; a statement assembled at runtime; a row
 * written by hand on the server; or a rename: the aggregate has none, and
 * `theNameOfAnOrganizationNeverChanges` is what says so.
 *
 * @internal
 */
#[CoversNothing]
final class SecondOrganizationGateTest extends TestCase
{
    private const string CREATOR = 'src/Organization/Organization/Application/ProvisionOrganization.php';

    /** The names a file may import the aggregate under, a grouped import included. */
    private const string ALIAS = '/\bOrganization\s+as\s+(\w+)/i';

    private const string RAW_INSERT = '/\b(?:INSERT\s+INTO|MERGE\s+INTO|COPY)\s+'
        . '(?:"?\w+"?\s*\.\s*)?"?organization"?[\s(]/i';

    private const string SEED = 'make/pwa.mk';

    /** Where a second creator could be written outside `api/`. */
    private const array OUTSIDE = ['make', 'scripts', 'pwa/scripts', 'pwa/src', 'pwa/tests'];

    /** What a recipe that seeds or empties the database of the running stack is made of. */
    private const string REWRITES_THE_DATABASE = '/fixtures:load|schema:drop|\(call e2e_\w+|'
        . 'organization:(?:provision|administrator:create)/';

    /** DBAL's own insert, on a connection or on its query builder. */
    private const string DBAL_INSERT = '/->\s*insert\(\s*(?:table:\s*)?[\'"](?:\w+\.)?"?organization"?[\'"]/i';

    #[Test]
    public function onlyTheProvisioningUseCaseCreatesAnOrganization(): void
    {
        $creators = [];

        foreach ([ApiSourceFiles::root(), $this->apiRoot() . '/migrations'] as $root) {
            foreach (ApiSourceFiles::phpFiles($root) as $file) {
                $code = PhpSource::withoutComments((string) \file_get_contents($file->getPathname()));

                if ($this->creates($code)) {
                    $creators[] = \substr($file->getPathname(), \strlen($this->apiRoot()) + 1);
                }
            }
        }

        $this->assertSame([self::CREATOR], $creators);
    }

    #[Test]
    public function outsideTheApiOnlyTheSeedOfTheEndToEndSuiteCreatesOne(): void
    {
        $root = $this->repositoryRoot();
        $creators = [];
        $read = 0;

        foreach (self::OUTSIDE as $directory) {
            $files = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($root . '/' . $directory, FilesystemIterator::SKIP_DOTS),
            );

            foreach ($files as $file) {
                if (!$file instanceof SplFileInfo || !$file->isFile()) {
                    continue;
                }

                ++$read;
                $contents = (string) \file_get_contents($file->getPathname());

                if (
                    1 === \preg_match(self::RAW_INSERT, $contents)
                    || \str_contains($contents, 'organization:provision')
                ) {
                    $creators[] = \substr($file->getPathname(), \strlen($root) + 1);
                }
            }
        }

        $this->assertGreaterThan(1000, $read, 'the sweep no longer reaches what it was built over');
        $this->assertSame([self::SEED], $creators);
    }

    #[Test]
    public function whatSeedsOrEmptiesTheDatabaseRefusesFirstAnyStackButADevelopmentOne(): void
    {
        $guarded = [];

        foreach (\glob($this->repositoryRoot() . '/make/*.mk') ?: [] as $module) {
            foreach ($this->recipes((string) \file_get_contents($module)) as $target => $recipe) {
                if (1 === \preg_match(self::REWRITES_THE_DATABASE, \implode("\n", $recipe))) {
                    $this->assertSame(\sprintf("\t$(call guard_dev_database,%s)", $target), $recipe[0], $target);
                    $guarded[] = $target;
                }
            }
        }

        \sort($guarded);
        $this->assertSame(['db.drop', 'db.load.fixtures', 'pwa.test.e2e.seed'], $guarded);
    }

    /** ENV is what whoever types the command says, and it is `dev` when they say nothing. */
    #[Test]
    public function theGuardAsksTheStackAndNotOnlyWhoeverTypes(): void
    {
        $config = (string) \file_get_contents($this->repositoryRoot() . '/make/config.mk');

        $this->assertSame(1, \preg_match('/^define guard_dev_database\n(.+?)^endef$/ms', $config, $guard));
        $this->assertStringContainsString('$(call guard_var_writable,$(1))', $guard[1]);
        $this->assertStringContainsString('$(PHP_ENVIRONMENT)', $guard[1]);
        $this->assertStringContainsString('$(PHP_SERVICE) printenv APP_ENV', $config);
    }

    /**
     * The factory is the only way to build the aggregate, which is what makes looking for its name enough.
     */
    #[Test]
    public function theAggregateIsBuiltByItsFactoryAlone(): void
    {
        $this->assertTrue((new ReflectionClass(Organization::class))->getConstructor()?->isPrivate());
    }

    /** A rename would be the second writer of a name, and owes the lock the first one takes. */
    #[Test]
    public function theNameOfAnOrganizationNeverChanges(): void
    {
        $this->assertTrue((new ReflectionClass(Organization::class))->getProperty('name')->isReadOnly());
    }

    #[Test]
    public function eachWayOfWritingOneIsRecognised(): void
    {
        $this->assertTrue($this->creates('Organization::provision($id, $name);'));
        $this->assertTrue($this->creates('$factory = Organization::provision(...);'));
        $this->assertTrue($this->creates("'INSERT INTO organization (id, name) VALUES (:id, :name)'"));
        $this->assertTrue($this->creates("'INSERT INTO public.organization (id) VALUES (:id)'"));
        $this->assertTrue($this->creates('use Some\Entity\Organization as Tenant; Tenant::provision($id, $name);'));
        $this->assertTrue($this->creates('use Some\{Organization as Tenant, Other}; Tenant::provision($id, $name);'));
        $this->assertTrue($this->creates("\$connection->insert('organization', ['id' => 1]);"));
        $this->assertTrue($this->creates("\$builder\n    ->insert('public.organization')"));
        $this->assertFalse($this->creates("\$connection->insert('organization_note', ['id' => 1]);"));
        $this->assertFalse($this->creates("'INSERT INTO organization_note (id) VALUES (:id)'"));
        $this->assertFalse($this->creates("'SELECT id FROM organization'"));
    }

    private function creates(string $code): bool
    {
        \preg_match_all(self::ALIAS, $code, $aliases);
        $factory = \sprintf('/\b(?:%s)\s*::\s*provision\b/', \implode('|', ['Organization', ...$aliases[1]]));

        return \array_any(
            [$factory, self::RAW_INSERT, self::DBAL_INSERT],
            static fn (string $way): bool => 1 === \preg_match($way, $code),
        );
    }

    /**
     * @return array<string, non-empty-list<string>> the lines of each recipe by target
     */
    private function recipes(string $makefile): array
    {
        $recipes = [];
        $target = null;

        foreach (\explode("\n", $makefile) as $line) {
            if (null !== $target && \str_starts_with($line, "\t")) {
                $recipes[$target][] = $line;
            } elseif ('' !== \trim($line)) {
                $target = 1 === \preg_match('/^([\w.%-]+):(?!=)/', $line, $declared) ? $declared[1] : null;
            }
        }

        return $recipes;
    }

    private function repositoryRoot(): string
    {
        $root = RepositoryRoot::path();
        $this->assertIsString($root, 'The repository is unreachable: the bind mount at /app/repo is missing.');

        return $root;
    }

    private function apiRoot(): string
    {
        return \dirname(__DIR__, 3);
    }
}
