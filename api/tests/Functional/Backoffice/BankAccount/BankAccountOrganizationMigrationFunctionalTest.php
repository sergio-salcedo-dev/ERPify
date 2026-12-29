<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Backoffice\BankAccount;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\Exception\AbortMigration;
use Doctrine\ORM\EntityManagerInterface;
use DoctrineMigrations\Version20261229020000;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Support\Database\OwnerConnection;
use Override;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * What the migration that gives accounts an organization accepts, asked in both directions of the same rows: a `down()`
 * that passes where `up()` would then refuse leaves an installation that cannot be deployed again.
 *
 * A migration only queues its statements, so no schema changes here.
 *
 * @internal
 */
#[CoversNothing]
final class BankAccountOrganizationMigrationFunctionalTest extends KernelTestCase
{
    use ResolvesContainerServices;

    private Connection $owner;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
        require_once \dirname(__DIR__, 4) . '/migrations/2026/Version20261229020000.php';
        $this->owner = OwnerConnection::openBeside($this->service(EntityManagerInterface::class)->getConnection());
        $this->owner->beginTransaction();
        $this->owner->executeStatement('TRUNCATE organization, event_store CASCADE');
    }

    protected function tearDown(): void
    {
        $this->owner->rollBack();
        $this->owner->close();
        parent::tearDown();
    }

    #[Test]
    #[TestWith([1, true, true, true])]
    #[TestWith([2, false, false, true])]
    #[TestWith([2, true, false, false])]
    #[TestWith([2, false, true, false])]
    public function bothDirectionsAcceptTheSameInstallations(
        int $organizations,
        bool $account,
        bool $event,
        bool $accepted,
    ): void {
        $this->plant($organizations, $account, $event);

        $this->assertSame($accepted, $this->accepts('up'), 'up()');
        $this->assertSame($accepted, $this->accepts('down'), 'down()');
    }

    private function accepts(string $direction): bool
    {
        $migration = new Version20261229020000($this->owner, new NullLogger());

        try {
            'up' === $direction ? $migration->up(new Schema()) : $migration->down(new Schema());
        } catch (AbortMigration) {
            return false;
        }

        $this->assertNotSame([], $migration->getSql());

        return true;
    }

    private function plant(int $organizations, bool $account, bool $event): void
    {
        $organizationId = '';

        for ($planted = 0; $planted < $organizations; ++$planted) {
            $organizationId = Uuid::generate();
            $this->owner->executeStatement(
                "INSERT INTO organization (id, name, created_at, updated_at) VALUES (?, 'Planted', now(), now())",
                [$organizationId],
            );
        }

        if ($account) {
            $this->owner->executeStatement(
                'INSERT INTO bank (id, organization_id, name, name_normalized, short_name, created_at, updated_at) '
                . "VALUES (:id, :id, 'Bank', 'bank', 'BANK', now(), now())",
                ['id' => $organizationId],
            );
            $this->owner->executeStatement(
                'INSERT INTO bank_account (id, organization_id, bank_id, holder_name, holder_name_normalized, iban, '
                . 'currency, status, created_at, updated_at) '
                . "VALUES (:id, :id, :id, 'Holder', 'holder', 'X1', 'EUR', 'ACTIVE', now(), now())",
                ['id' => $organizationId],
            );
        }

        if ($event) {
            $this->owner->executeStatement(
                'INSERT INTO event_store (event_id, event_name, aggregate_type, aggregate_id, aggregate_version, '
                . 'payload, metadata, occurred_on, recorded_on, tenant_id) '
                . "VALUES (:id, 'planted', 'Backoffice.BankAccount', :id, 1, '{}', '{}', now(), now(), :id)",
                ['id' => $organizationId],
            );
        }
    }
}
