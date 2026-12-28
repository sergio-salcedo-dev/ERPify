<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Backoffice\Bank\Infrastructure\Persistence;

use Closure;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\Event\GenerateSchemaEventArgs;
use Erpify\Backoffice\Bank\Infrastructure\Persistence\BankCountOrganizationForeignKeySchemaListener;
use Erpify\Backoffice\Bank\Infrastructure\Persistence\BankOrganizationForeignKeySchemaListener;
use Erpify\Shared\Persistence\Infrastructure\InjectedForeignKeySchemaListener;
use Erpify\Tests\Support\Persistence\SchemaFixture;
use Erpify\Tests\Support\Persistence\SchemaShape;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Both tables of the module that an organization owns keep their foreign key to it in the generated schema.
 *
 * @internal
 */
#[CoversClass(BankOrganizationForeignKeySchemaListener::class)]
#[CoversClass(BankCountOrganizationForeignKeySchemaListener::class)]
final class BankForeignKeySchemaListenersTest extends TestCase
{
    /**
     * @param Closure(): InjectedForeignKeySchemaListener $listener
     * @param non-empty-string                            $table
     */
    #[Test]
    #[DataProvider('provideATableOfAnOrganizationReferencesItCases')]
    public function aTableOfAnOrganizationReferencesIt(
        Closure $listener,
        string $table,
        string $foreignKey,
    ): void {
        $schema = Schema::editor()
            ->addTable(SchemaFixture::table('organization', 'id'))
            ->addTable(SchemaFixture::table($table, 'organization_id'))
            ->create()
        ;
        $args = new GenerateSchemaEventArgs($this->createStub(EntityManagerInterface::class), $schema);

        $listener()->postGenerateSchema($args);

        $keys = $args->getSchema()->getTable($table)->getForeignKeys();
        $this->assertSame([$foreignKey], \array_keys($keys));
        $key = $args->getSchema()->getTable($table)->getForeignKey($foreignKey);
        $this->assertSame(['organization_id'], SchemaShape::names($key->getReferencingColumnNames()));
        $this->assertSame('organization', $key->getReferencedTableName()->toString());
        $this->assertSame(['id'], SchemaShape::names($key->getReferencedColumnNames()));
    }

    /**
     * @return iterable<string, array{Closure(): InjectedForeignKeySchemaListener, non-empty-string, string}>
     */
    public static function provideATableOfAnOrganizationReferencesItCases(): iterable
    {
        yield 'the bank' => [
            static fn (): InjectedForeignKeySchemaListener => new BankOrganizationForeignKeySchemaListener(),
            'bank',
            'fk_bank_organization',
        ];
        yield 'its total' => [
            static fn (): InjectedForeignKeySchemaListener => new BankCountOrganizationForeignKeySchemaListener(),
            'bank_count',
            'fk_bank_count_organization',
        ];
    }
}
