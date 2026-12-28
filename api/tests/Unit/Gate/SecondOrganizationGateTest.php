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
 * One use case creates organizations, and it refuses a second one. While a table, a route or an entry point is
 * still owed its isolation, a second organization may exist only in a test, so any other way to write one has to be
 * a decision somebody reviews.
 *
 * `ProvisionOrganizationTest` holds the refusal over a double and `BootstrapCommandsTest` over the
 * database; this gate holds that nothing goes round it.
 *
 * **What a green does not prove:** a statement assembled at runtime, a row written by hand on the server, or the
 * race of two provisions at once, which only the console could run.
 *
 * @internal
 */
#[CoversNothing]
final class SecondOrganizationGateTest extends TestCase
{
    private const string CREATOR = 'src/Organization/Organization/Application/ProvisionOrganization.php';

    private const string FACTORY_CALL = '/\bOrganization\s*::\s*provision\b/';

    private const string RAW_INSERT = '/\b(?:INSERT\s+INTO|MERGE\s+INTO|COPY)\s+"?organization"?[\s(]/i';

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

    #[Test]
    public function eachWayOfWritingOneIsRecognised(): void
    {
        $this->assertTrue($this->creates('Organization::provision($id, $name);'));
        $this->assertTrue($this->creates('$factory = Organization::provision(...);'));
        $this->assertTrue($this->creates("'INSERT INTO organization (id, name) VALUES (:id, :name)'"));
        $this->assertFalse($this->creates("'INSERT INTO organization_note (id) VALUES (:id)'"));
        $this->assertFalse($this->creates("'SELECT id FROM organization'"));
    }

    private function creates(string $code): bool
    {
        return 1 === \preg_match(self::FACTORY_CALL, $code) || 1 === \preg_match(self::RAW_INSERT, $code);
    }

    private function apiRoot(): string
    {
        return \dirname(__DIR__, 3);
    }
}
