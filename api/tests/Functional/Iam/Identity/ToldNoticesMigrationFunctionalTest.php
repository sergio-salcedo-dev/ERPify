<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Identity;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Doctrine\ORM\EntityManagerInterface;
use DoctrineMigrations\Version20261229170702;
use DoctrineMigrations\Version20261230051300;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Support\Database\OwnerConnection;
use Override;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The migration down and up again over rows as the previous version leaves them, in a transaction that is never
 * committed: who is still owed a notice of a lockout afterwards, and how long the administrators' next alert waits.
 *
 * @internal
 */
#[CoversNothing]
final class ToldNoticesMigrationFunctionalTest extends KernelTestCase
{
    use ResolvesContainerServices;

    private Connection $owner;

    #[Override]
    protected function setUp(): void
    {
        require_once \dirname(__DIR__, 4) . '/migrations/2026/Version20261229170702.php';
        require_once \dirname(__DIR__, 4) . '/migrations/2026/Version20261230051300.php';

        self::bootKernel();
        $this->owner = OwnerConnection::beside($this->service(EntityManagerInterface::class)->getConnection());
        $this->owner->beginTransaction();
        // It refuses a status this one has to read, so it is the first to go back.
        $this->apply(new Version20261230051300($this->owner, new NullLogger()), 'down');
        $this->migrate('down');
    }

    protected function tearDown(): void
    {
        $this->owner->rollBack();
        parent::tearDown();
    }

    /** Only a lock still in force that no notice followed is news to its owner. */
    #[Test]
    public function onlyTheOwnerOfALockInForceNobodyToldThemOfIsStillOwedANotice(): void
    {
        $inForce = "locked_until = NOW() AT TIME ZONE 'UTC' + INTERVAL '10 minutes'";
        $rows = [
            'in force, untold' => [$inForce . ', lockout_seq = 3', true],
            'in force, told of an earlier one yesterday' => [
                $inForce . ', lockout_seq = 3, ' . $this->notified('1 day'),
                true,
            ],
            'in force, told since it tripped' => [
                $inForce . ', lockout_seq = 3, ' . $this->notified('2 minutes'),
                false,
            ],
            'in force, tripped before lockouts were counted' => [$inForce . ', lockout_seq = 0', true],
            'in force, of an account retired since' => [
                $inForce . ", lockout_seq = 3, status = 'DEACTIVATED'",
                false,
            ],
            'lapsed' => ["locked_until = NOW() AT TIME ZONE 'UTC' - INTERVAL '1 minute', lockout_seq = 3", false],
            'lifted, its alert to administrators waiting' => ['lockout_seq = 3, lockout_reported_seq = 2', false],
            'never locked' => ['lockout_seq = 0', false],
        ];
        $ids = \array_map(fn (array $row): string => $this->seed($row[0]), $rows);

        $this->migrate('up');

        $this->assertSame(
            \array_map(static fn (array $row): bool => $row[1], $rows),
            \array_map(
                fn (string $id): mixed => $this->read($id, 'lockout_seq > lockout_notified_seq'),
                $ids,
            ),
        );
        $this->assertTrue($this->read(
            $ids['in force, untold'],
            "last_lockout_at = locked_until - INTERVAL '15 minutes'",
        ));
        $this->assertNull($this->read($ids['lifted, its alert to administrators waiting'], 'last_lockout_at'));
    }

    /** An alert already sent is the first of a run, so the next one does not go at the pace of none. */
    #[Test]
    public function anAlertAlreadySentIsTheFirstOfItsRun(): void
    {
        $alerted = $this->seed('lockout_seq = 2, lockout_reported_seq = 1, lockout_alerted_at = NOW()');
        $neverAlerted = $this->seed('lockout_seq = 2');

        $this->migrate('up');

        $this->assertSame(1, $this->read($alerted, 'lockout_alert_run'));
        $this->assertSame(0, $this->read($neverAlerted, 'lockout_alert_run'));
    }

    /** What the previous version writes while it still serves names none of the new columns. */
    #[Test]
    public function thePreviousVersionCanStillWriteItsRows(): void
    {
        $this->migrate('up');
        $id = $this->seed('lockout_seq = 0');
        $this->owner->executeStatement(
            'INSERT INTO identity_owed_administrator_alert (id, user_id, kind, created_at, attempts, next_attempt_at) '
            . "VALUES (CAST(? AS uuid), CAST(? AS uuid), 'sign-in-lock', NOW(), 0, NOW())",
            [Uuid::generate(), $id],
        );

        $this->assertSame(0, $this->read($id, 'lockout_notice_attempts'));
        $this->assertNull($this->read($id, 'lockout_notice_failing_since'));
    }

    private function notified(string $ago): string
    {
        return "lockout_notified_at = NOW() AT TIME ZONE 'UTC' - INTERVAL '{$ago}'";
    }

    private function migrate(string $direction): void
    {
        $this->apply(new Version20261229170702($this->owner, new NullLogger()), $direction);
    }

    private function apply(AbstractMigration $migration, string $direction): void
    {
        'down' === $direction ? $migration->down(new Schema()) : $migration->up(new Schema());

        foreach ($migration->getSql() as $query) {
            $this->owner->executeStatement($query->getStatement());
        }
    }

    private function seed(string $state): string
    {
        $id = Uuid::generate();
        $this->owner->executeStatement(
            'INSERT INTO identity_user (id, email, password_hash, status, failed_attempts, created_at, updated_at) '
            . "VALUES (CAST(? AS uuid), ?, 'hash', 'ACTIVE', 0, NOW(), NOW())",
            [$id, \sprintf('told-%s@erpify.test', \str_replace('-', '', $id))],
        );
        $this->owner->executeStatement("UPDATE identity_user SET {$state} WHERE id = CAST(? AS uuid)", [$id]);

        return $id;
    }

    private function read(string $id, string $expression): mixed
    {
        return $this->owner->fetchOne("SELECT {$expression} FROM identity_user WHERE id = CAST(? AS uuid)", [$id]);
    }
}
