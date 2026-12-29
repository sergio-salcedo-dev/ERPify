<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Gate;

use Erpify\Organization\Organization\Domain\Entity\Organization;
use Erpify\Tests\Support\ApiSourceFiles;
use Erpify\Tests\Support\PhpSource;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * One use case creates organizations, and what it holds is held nowhere else: it refuses a further one while a table,
 * a route or an entry point is still owed its isolation, and it takes the lock under which two organizations cannot
 * end up with one name, which no index of the database repeats. Any other writer of the row goes round both, so it has
 * to be a decision somebody reviews, and it takes the same lock.
 *
 * `ProvisionOrganizationTest` holds the refusals over doubles, `SecondOrganizationFunctionalTest` over the database
 * and `ProvisionOrganizationFunctionalTest` two provisions at once; this gate holds that nothing goes round them.
 *
 * **What a green does not prove:** a statement assembled at runtime, a row written by hand on the server, or a
 * rename: the aggregate has none, and `theNameOfAnOrganizationNeverChanges` is what says so.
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

    private function apiRoot(): string
    {
        return \dirname(__DIR__, 3);
    }
}
