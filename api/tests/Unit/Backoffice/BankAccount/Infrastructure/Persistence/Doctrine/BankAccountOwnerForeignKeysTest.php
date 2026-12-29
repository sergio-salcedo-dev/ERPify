<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Backoffice\BankAccount\Infrastructure\Persistence\Doctrine;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\Event\GenerateSchemaEventArgs;
use Erpify\Backoffice\BankAccount\Infrastructure\Persistence\Doctrine as Listeners;
use Erpify\Shared\Persistence\Infrastructure\InjectedForeignKeySchemaListener;
use Erpify\Tests\Support\Persistence\SchemaFixture;
use Erpify\Tests\Support\Persistence\SchemaShape;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The keys that hold an account and its evidence to one organization.
 *
 * @internal
 */
#[CoversClass(Listeners\BankAccountOrganizationForeignKeySchemaListener::class)]
#[CoversClass(Listeners\BankAccountEvidenceOrganizationForeignKeySchemaListener::class)]
#[CoversClass(Listeners\BankAccountEvidenceAccountForeignKeySchemaListener::class)]
#[CoversClass(InjectedForeignKeySchemaListener::class)]
final class BankAccountOwnerForeignKeysTest extends TestCase
{
    /**
     * @param non-empty-string $table
     * @param non-empty-string $referenced
     * @param list<string>     $columns
     * @param list<string>     $referencedColumns
     */
    #[Test]
    #[DataProvider('provideTheKeyIsInTheSchemaCases')]
    public function theKeyIsInTheSchema(
        InjectedForeignKeySchemaListener $listener,
        string $table,
        string $foreignKey,
        string $referenced,
        array $columns,
        array $referencedColumns,
    ): void {
        $schema = Schema::editor()
            ->addTable(SchemaFixture::table($referenced, 'id', 'organization_id'))
            ->addTable(SchemaFixture::table($table, 'organization_id', 'bank_account_id'))
            ->create()
        ;
        $args = new GenerateSchemaEventArgs($this->createStub(EntityManagerInterface::class), $schema);

        $listener->postGenerateSchema($args);

        $injected = $args->getSchema()->getTable($table);
        $this->assertSame([$foreignKey], \array_keys($injected->getForeignKeys()));
        $key = $injected->getForeignKey($foreignKey);
        $this->assertSame($columns, SchemaShape::names($key->getReferencingColumnNames()));
        $this->assertSame($referenced, $key->getReferencedTableName()->toString());
        $this->assertSame($referencedColumns, SchemaShape::names($key->getReferencedColumnNames()));
    }

    /**
     * @return iterable<string, array{
     *     InjectedForeignKeySchemaListener,
     *     non-empty-string,
     *     string,
     *     non-empty-string,
     *     list<string>,
     *     list<string>,
     * }>
     */
    public static function provideTheKeyIsInTheSchemaCases(): iterable
    {
        yield 'an account to its organization' => [
            new Listeners\BankAccountOrganizationForeignKeySchemaListener(),
            'bank_account',
            'fk_bank_account_organization',
            'organization',
            ['organization_id'],
            ['id'],
        ];
        yield 'evidence to its organization' => [
            new Listeners\BankAccountEvidenceOrganizationForeignKeySchemaListener(),
            'bank_account_evidence',
            'fk_bank_account_evidence_organization',
            'organization',
            ['organization_id'],
            ['id'],
        ];
        yield 'evidence to an account of its organization' => [
            new Listeners\BankAccountEvidenceAccountForeignKeySchemaListener(),
            'bank_account_evidence',
            'fk_bank_account_evidence_organization_account',
            'bank_account',
            ['organization_id', 'bank_account_id'],
            ['organization_id', 'id'],
        ];
    }
}
