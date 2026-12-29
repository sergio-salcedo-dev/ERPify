<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Gate;

use Erpify\Backoffice\Bank\Domain\Entity\Bank;
use Erpify\Organization\Membership\Domain\Entity\Membership;
use Erpify\Shared\Tenancy\Infrastructure\Registry\TenancyRegistry;
use Erpify\Tests\Support\AllowlistFile;
use Erpify\Tests\Support\ApiSourceFiles;
use Erpify\Tests\Support\RepositoryRoot;
use Erpify\Tests\Support\TenancyTableRules;
use Erpify\Tests\Support\TenantPredicateRules;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * No statement in `api/src` reaches an isolated table, a tenant's or a log held by its policy, without naming the
 * organization, except the methods `api/.tenant-bypass-allowlist` gives a reason for. What it cannot see is that
 * file's header.
 *
 * @internal
 */
#[CoversNothing]
final class TenantPredicateGateTest extends TestCase
{
    #[Test]
    public function everyStatementOverAnIsolatedTableNamesTheOrganizationOrSaysWhyNot(): void
    {
        $found = $this->violationsInSrc();
        $unexplained = \array_diff_key($found, $this->exemptions());

        $this->assertSame([], $unexplained, 'These methods answer with, or change, the rows of every organization. '
            . 'Load by (organizationId, id) through a query that binds `:organizationId`; a sweep that acts for no '
            . 'organization goes in api/.tenant-bypass-allowlist with its reason.');
    }

    #[Test]
    public function everyExemptionIsStillNeeded(): void
    {
        $stale = \array_diff_key($this->exemptions(), $this->violationsInSrc());

        $this->assertSame([], $stale, 'These lines of api/.tenant-bypass-allowlist exempt nothing: the method is '
            . 'gone, or it names the organization now. Remove them, or the next query there is exempt unread.');
    }

    /** Both directions above are green over an empty subject, so the subject is asserted on its own. */
    #[Test]
    public function theSubjectIsTheIsolatedTablesAndTheirEntities(): void
    {
        $tables = $this->isolatedTables();

        $this->assertContains('bank', $tables);
        $this->assertContains('bank_count', $tables);
        $this->assertContains('membership', $tables);
        $this->assertContains('audit_log', $tables);
        $this->assertNotContains('event_store', $tables);
        $this->assertArrayHasKey(Bank::class, $this->entitiesOf($tables));
        $this->assertArrayHasKey(Membership::class, $this->entitiesOf($tables));
    }

    /**
     * @return array<string, list<string>> what is wrong, by `<file>::<method>`
     */
    private function violationsInSrc(): array
    {
        $tables = $this->isolatedTables();
        $rules = new TenantPredicateRules($tables, $this->entitiesOf($tables));
        $found = [];

        foreach ($this->sources() as $file => $source) {
            foreach ($rules->violationsIn($source) as $method => $violations) {
                $found[$file . '::' . $method] = $violations;
            }
        }

        return $found;
    }

    /**
     * @return array<string, string> the reason, by `<file>::<method>`
     */
    private function exemptions(): array
    {
        $exemptions = [];

        foreach (AllowlistFile::entries(RepositoryRoot::path() . '/api/.tenant-bypass-allowlist') as $line) {
            $sides = \explode(' => ', $line, 2);
            $method = \trim($sides[0]);
            $reason = \trim($sides[1] ?? '');

            $this->assertNotSame('', $reason, 'An exemption states its reason: ' . $line);

            // The holders of the connection no policy holds are DatabaseRoleHoldersGateTest's to judge.
            if (!\str_ends_with($method, '::sweep connection')) {
                $exemptions[$method] = $reason;
            }
        }

        return $exemptions;
    }

    /**
     * @return list<string>
     */
    private function isolatedTables(): array
    {
        $tables = [];

        foreach (TenancyRegistry::read(RepositoryRoot::path() . '/api/.tenancy-table-policy') as $table => $line) {
            if (
                TenancyTableRules::hasPolicy($line)
                || (TenancyTableRules::TENANT_OWNED === $line->verdict && !$line->isOwed())
            ) {
                $tables[] = $table;
            }
        }

        return $tables;
    }

    /**
     * @param list<string> $tables
     *
     * @return array<string, string> the table of each mapped entity, by class name
     */
    private function entitiesOf(array $tables): array
    {
        $entities = [];

        foreach ($this->sources() as $file => $source) {
            if (
                1 === \preg_match('/#\[ORM\\\Table\(\s*name:\s*\'(\w+)\'/', $source, $match)
                && \in_array($match[1], $tables, true)
            ) {
                $entities['Erpify\\' . \str_replace('/', '\\', \substr($file, 0, -4))] = $match[1];
            }
        }

        return $entities;
    }

    /**
     * @return iterable<string, string> every source file, by path under `src`
     */
    private function sources(): iterable
    {
        $prefix = \strlen(ApiSourceFiles::root()) + 1;

        foreach (ApiSourceFiles::phpFiles() as $file) {
            yield \substr($file->getPathname(), $prefix) => (string) \file_get_contents($file->getPathname());
        }
    }
}
