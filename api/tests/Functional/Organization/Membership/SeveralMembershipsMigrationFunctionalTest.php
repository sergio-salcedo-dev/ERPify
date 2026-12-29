<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Organization\Membership;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\Exception\AbortMigration;
use Doctrine\ORM\EntityManagerInterface;
use DoctrineMigrations\Version20261229130000;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Support\Database\OwnerConnection;
use Override;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The migration down and up again over rows, in a transaction that is never committed.
 *
 * @internal
 */
#[CoversNothing]
final class SeveralMembershipsMigrationFunctionalTest extends KernelTestCase
{
    use ResolvesContainerServices;

    private Connection $application;

    private Connection $owner;

    private string $userId;

    #[Override]
    protected function setUp(): void
    {
        require_once \dirname(__DIR__, 4) . '/migrations/2026/Version20261229130000.php';

        self::bootKernel();
        $this->application = $this->service(EntityManagerInterface::class)->getConnection();
        $this->owner = OwnerConnection::beside($this->application);
        $this->owner->beginTransaction();
        // Whatever another test left behind would decide the count.
        $this->owner->executeStatement('DELETE FROM membership');
        $this->userId = Uuid::generate();
        $this->join(FixedTenantContext::ORGANIZATION_ID);
        $this->open();
    }

    protected function tearDown(): void
    {
        $this->owner->rollBack();
        parent::tearDown();
    }

    #[Test]
    public function itGoesDownAndUpAgainOverTheRowsOfPeopleOfOneOrganization(): void
    {
        $this->migrate('down');
        $this->assertNotContains('choice_owed', $this->columnsOfASession());

        // What the previous image writes, and what it holds to.
        $this->open();
        $this->owner->executeStatement('SAVEPOINT a_second_one');

        try {
            $this->join(FixedTenantContext::OTHER_ORGANIZATION_ID);
            $this->fail('The previous version holds a person to one membership.');
        } catch (UniqueConstraintViolationException) {
            $this->owner->executeStatement('ROLLBACK TO SAVEPOINT a_second_one');
        }

        $this->migrate('up');

        $this->join(FixedTenantContext::OTHER_ORGANIZATION_ID);
        $this->assertSame([false], $this->owner->fetchFirstColumn(
            'SELECT DISTINCT choice_owed FROM iam_session WHERE user_id = CAST(? AS uuid)',
            [$this->userId],
        ));
    }

    /** What the previous image sends once the new schema is there names no such column. */
    #[Test]
    public function aSessionThatSaysNothingOfTheChoiceOwesNone(): void
    {
        $this->assertSame([false], $this->owner->fetchFirstColumn(
            'SELECT choice_owed FROM iam_session WHERE user_id = CAST(? AS uuid)',
            [$this->userId],
        ));
    }

    #[Test]
    public function itRefusesToGoDownWhileSomebodyBelongsToSeveral(): void
    {
        $this->join(FixedTenantContext::OTHER_ORGANIZATION_ID);

        $this->expectException(AbortMigration::class);
        $this->expectExceptionMessageIsOrContains('1 person(s) belong to several organizations');

        $this->migrate('down');
    }

    #[Test]
    public function itRefusesToGoDownAsARoleThatCannotTell(): void
    {
        $this->expectException(AbortMigration::class);
        $this->expectExceptionMessageIsOrContains('BYPASSRLS');

        (new Version20261229130000($this->application, new NullLogger()))->down(new Schema());
    }

    private function migrate(string $direction): void
    {
        $migration = new Version20261229130000($this->owner, new NullLogger());
        'down' === $direction ? $migration->down(new Schema()) : $migration->up(new Schema());

        foreach ($migration->getSql() as $query) {
            $this->owner->executeStatement($query->getStatement());
        }
    }

    private function join(string $organizationId): void
    {
        $this->owner->executeStatement(
            "INSERT INTO organization (id, name, created_at, updated_at) VALUES (CAST(? AS uuid), 'One', NOW(), NOW()) "
            . 'ON CONFLICT (id) DO NOTHING',
            [$organizationId],
        );
        $this->owner->executeStatement(
            'INSERT INTO membership (id, user_id, organization_id, created_at, updated_at) '
            . 'VALUES (CAST(? AS uuid), CAST(? AS uuid), CAST(? AS uuid), NOW(), NOW())',
            [Uuid::generate(), $this->userId, $organizationId],
        );
    }

    private function open(): void
    {
        $this->owner->executeStatement(
            'INSERT INTO iam_session (id, user_id, organization_id, device, status, expires_at, created_at, '
            . 'updated_at) '
            . "VALUES (CAST(? AS uuid), CAST(? AS uuid), CAST(? AS uuid), 'a device', 'ACTIVE', NOW(), NOW(), NOW())",
            [Uuid::generate(), $this->userId, FixedTenantContext::ORGANIZATION_ID],
        );
    }

    /** @return list<mixed> */
    private function columnsOfASession(): array
    {
        return $this->owner->fetchFirstColumn(
            "SELECT column_name FROM information_schema.columns WHERE table_name = 'iam_session'",
        );
    }
}
