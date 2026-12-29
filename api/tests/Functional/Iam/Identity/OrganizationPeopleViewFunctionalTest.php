<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Identity;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Erpify\Iam\Identity\Infrastructure\Persistence\Doctrine\OrganizationPeopleViewSchemaListener;
use Erpify\Iam\Identity\Infrastructure\Persistence\Doctrine\OrganizationPerson;
use Erpify\Tests\Functional\ResolvesContainerServices;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The view behind the register is mapped as an entity and is no table: the schema tools leave it alone, its columns are
 * the ones the mapping names, and the policies that hold its tables hold whoever reads it.
 *
 * @internal
 */
#[CoversClass(OrganizationPeopleViewSchemaListener::class)]
final class OrganizationPeopleViewFunctionalTest extends KernelTestCase
{
    use ResolvesContainerServices;

    #[Test]
    public function theSchemaToolsLeaveTheViewAlone(): void
    {
        $manager = $this->service(EntityManagerInterface::class);
        $schema = (new SchemaTool($manager))->getSchemaFromMetadata($manager->getMetadataFactory()->getAllMetadata());
        $filter = $manager->getConnection()->getConfiguration()->getSchemaAssetsFilter();

        $this->assertFalse($schema->hasTable(OrganizationPerson::VIEW));
        $this->assertTrue($schema->hasTable('membership'));
        $this->assertFalse($filter(OrganizationPerson::VIEW));
        $this->assertTrue($filter('membership'));
    }

    #[Test]
    public function theViewHasTheColumnsOfItsMappingAndRunsWithTheRightsOfWhoeverReadsIt(): void
    {
        $connection = $this->service(Connection::class);
        $mapped = $this->service(EntityManagerInterface::class)
            ->getClassMetadata(OrganizationPerson::class)
            ->getColumnNames()
        ;

        $this->assertEqualsCanonicalizing($mapped, $connection->fetchFirstColumn(
            'SELECT column_name FROM information_schema.columns WHERE table_name = ?',
            [OrganizationPerson::VIEW],
        ));
        $this->assertTrue($connection->fetchOne(
            "SELECT 'security_invoker=true' = ANY(reloptions) FROM pg_class WHERE relname = ?",
            [OrganizationPerson::VIEW],
        ));
    }
}
