<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Shared\Privacy;

use Doctrine\DBAL\Connection;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Support\Database\OwnerConnection;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * No foreign key references `identity_user`: deleting an identity cascades to nothing, so every column that holds a
 * person's id owes its erasure to a use case (`api/.person-reference-policy`). Asked of Postgres rather than of the
 * mapping, because the mapping carries no key across a module boundary and a migration can add one by hand.
 *
 * A green proves it of the migrated schema of the test database. It does not prove that a column holding a person's
 * id is classified or erased, which are the person-reference gate's and the reconciler's.
 *
 * @internal
 */
#[CoversNothing]
final class NoForeignKeyToAnIdentityFunctionalTest extends KernelTestCase
{
    use ResolvesContainerServices;

    #[Test]
    public function noForeignKeyReferencesAnIdentity(): void
    {
        $this->assertSame(
            [],
            $this->foreignKeysTo('identity_user'),
            'A foreign key references `identity_user`. A cascade would delete rows without the use case that owns '
            . 'their erasure, and any other action makes an erasure depend on the order in which another module '
            . 'empties its table. Hold the id in a plain column and classify it in `api/.person-reference-policy`.',
        );
    }

    /** The same question about a table that is referenced, so an empty answer above is a fact and not a blind query. */
    #[Test]
    public function theQuestionSeesTheForeignKeysOfThisSchema(): void
    {
        $this->assertContains('membership.organization_id', $this->foreignKeysTo('organization'));
    }

    #[Test]
    public function aPlantedForeignKeyToAnIdentityIsNamed(): void
    {
        $connection = OwnerConnection::beside($this->service(Connection::class));
        $connection->beginTransaction();

        try {
            $connection->executeStatement(
                'CREATE TABLE planted_reference (person_id UUID REFERENCES identity_user (id) ON DELETE CASCADE)',
            );

            $this->assertSame(['planted_reference.person_id'], $this->foreignKeysTo('identity_user'));
        } finally {
            $connection->rollBack();
        }

        $this->assertSame([], $this->foreignKeysTo('identity_user'), 'the planted table left with its transaction');
    }

    /**
     * @return list<string> every `table.column` a foreign key to `$table` stands on, in order
     */
    private function foreignKeysTo(string $table): array
    {
        /** @var list<string> */
        return OwnerConnection::beside($this->service(Connection::class))->fetchFirstColumn(
            "SELECT c.conrelid::regclass::text || '.' || a.attname FROM pg_constraint c "
            . 'JOIN pg_attribute a ON a.attrelid = c.conrelid AND a.attnum = ANY (c.conkey) '
            . "WHERE c.contype = 'f' AND c.confrelid = CAST(:table AS regclass) ORDER BY 1",
            ['table' => $table],
        );
    }
}
