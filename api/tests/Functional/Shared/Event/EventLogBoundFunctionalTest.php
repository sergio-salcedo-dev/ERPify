<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Shared\Event;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Erpify\Iam\Session\Domain\Event\SessionStarted;
use Erpify\Shared\Event\Application\DomainEventSerializer;
use Erpify\Shared\Event\Application\EventLogHoldReader;
use Erpify\Shared\Event\Infrastructure\Persistence\DbalEventLogBound;
use Erpify\Shared\Event\Infrastructure\Persistence\DbalEventStore;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Functional\ResolvesRowSecurity;
use Erpify\Tests\Support\Database\OwnerConnection;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Asked as the role the application runs as, with the writer in a session of its own.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
#[CoversClass(DbalEventLogBound::class)]
#[CoversClass(DbalEventStore::class)]
final class EventLogBoundFunctionalTest extends KernelTestCase
{
    use ResolvesContainerServices;
    use ResolvesRowSecurity;

    private const int GIVEN = 100;

    private Connection $reader;

    private Connection $writer;

    private Connection $owner;

    private mixed $given;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->reader = $this->service(Connection::class);
        $this->writer = DriverManager::getConnection($this->reader->getParams(), $this->reader->getConfiguration());
        $this->owner = OwnerConnection::openBeside($this->reader);
        // Put back at the end: below the checkpoint of a projection, the events of other tests would not be projected.
        $this->given = $this->owner->fetchOne('SELECT last_value FROM event_store_sequence_seq');
        $this->owner->executeStatement('TRUNCATE event_store');
        $this->giveOut(self::GIVEN);
    }

    protected function tearDown(): void
    {
        if ($this->reader->isTransactionActive()) {
            $this->reader->rollBack();
        }
        $this->writer->close();
        $this->owner->executeStatement('TRUNCATE event_store');
        $this->owner->executeStatement(
            "SELECT setval('event_store_sequence_seq', GREATEST(CAST(? AS BIGINT), 1))",
            [$this->given],
        );
        $this->owner->close();
        parent::tearDown();
    }

    #[Test]
    public function itIsTheLastNumberGivenOutWhileNobodyIsAppending(): void
    {
        $this->appendOn($this->writer);

        $this->assertSame(self::GIVEN + 1, $this->bound());
    }

    /** One less than the event it covers: it was taken before the event was numbered. */
    #[Test]
    public function theFloorOfAnEventIsTheNumberBeforeItsOwn(): void
    {
        $this->writer->beginTransaction();

        foreach ([1, 2, 3] as $nth) {
            $this->appendOn($this->writer);

            $this->assertSame(
                [self::GIVEN + $nth - 1, self::GIVEN + $nth],
                $this->writer->fetchNumeric(
                    "SELECT MAX(l.objid::bigint), (SELECT last_value FROM event_store_sequence_seq) FROM pg_locks l
                    WHERE l.locktype = 'advisory' AND l.objsubid = 2 AND l.pid = pg_backend_pid()",
                ),
            );
        }
    }

    #[Test]
    public function itStaysBelowWhatAnOpenTransactionAppendedHoweverManyFollow(): void
    {
        $this->writer->beginTransaction();
        $this->appendOn($this->writer);
        $this->appendOn($this->reader);
        $this->appendOn($this->reader);
        $this->appendOn($this->writer);

        $this->assertSame(self::GIVEN, $this->bound());

        $this->writer->commit();
        $this->assertSame(self::GIVEN + 4, $this->bound());
    }

    /** A sequence that has given out nothing calls the first number it will give its last one. */
    #[Test]
    public function theFirstEventOfALogThatStartsAgainIsHeldBackToo(): void
    {
        $this->owner->executeStatement('TRUNCATE event_store RESTART IDENTITY');
        $this->assertSame(0, $this->bound());

        $this->writer->beginTransaction();
        $this->appendOn($this->writer);
        $this->appendOn($this->reader);

        $this->assertSame(0, $this->bound());
    }

    /** Whatever number it restarts at, it has given out none: nothing is read until it does, and nothing is passed. */
    #[Test]
    public function aSequenceThatRestartsAtANumberHasGivenOutNoneOfThem(): void
    {
        $this->owner->executeStatement('ALTER SEQUENCE event_store_sequence_seq RESTART WITH 500');
        $this->assertSame(0, $this->bound());

        $this->writer->beginTransaction();
        $this->appendOn($this->writer);
        $this->assertSame(0, $this->bound());

        $this->writer->commit();
        $this->assertSame(500, $this->bound());
    }

    /** A number above 32 bits does not fit in one half of the key. */
    #[Test]
    public function aFloorOfMoreThan32BitsIsReadBackWhole(): void
    {
        $far = 5 * 2 ** 31 + 7;
        $this->giveOut($far);
        $this->writer->beginTransaction();
        $this->appendOn($this->writer);
        $this->appendOn($this->reader);

        $this->assertSame($far, $this->bound());
    }

    #[Test]
    public function aFloorGoesWithTheSavepointItsEventIsUndoneWith(): void
    {
        $this->writer->beginTransaction();
        $this->writer->createSavepoint('attempt');
        $this->appendOn($this->writer);
        $this->assertSame(self::GIVEN, $this->bound());

        $this->writer->rollbackSavepoint('attempt');

        $this->assertTrue($this->writer->isTransactionActive());
        $this->assertSame(self::GIVEN + 1, $this->bound());
    }

    #[DataProvider('provideNoOtherLockIsReadAsAFloorCases')]
    #[Test]
    public function noOtherLockIsReadAsAFloor(string $lock): void
    {
        $this->writer->beginTransaction();
        $this->writer->executeStatement($lock);

        $this->assertSame(1, $this->writer->fetchOne(
            "SELECT COUNT(*) FROM pg_locks WHERE locktype = 'advisory' AND pid = pg_backend_pid()",
        ));
        $this->assertSame(self::GIVEN, $this->bound());
        $this->assertNull($this->service(EventLogHoldReader::class)->oldest());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideNoOtherLockIsReadAsAFloorCases(): iterable
    {
        yield 'of one part, with the same bits' => ['SELECT pg_advisory_lock_shared((1163284301::bigint << 32) + 3)'];
        yield 'of a class below' => ['SELECT pg_advisory_lock_shared(1163284300, 3)'];
        yield 'of a class above' => ['SELECT pg_advisory_lock_shared(1163284301 + 65536, 3)'];
        yield 'not shared' => ['SELECT pg_advisory_lock(1163284301, 3)'];
    }

    #[Test]
    public function aFloorInAnotherDatabaseOfTheServerIsNotOneOfThisLog(): void
    {
        $elsewhere = OwnerConnection::openBeside($this->reader, 'postgres');

        try {
            $elsewhere->executeStatement('SELECT pg_advisory_lock_shared(1163284301, 3)');
            $this->assertSame(self::GIVEN, $this->bound());
        } finally {
            $elsewhere->close();
        }
    }

    #[Test]
    public function theOldestTransactionThatAppendedIsToldByItsProcess(): void
    {
        $holds = $this->service(EventLogHoldReader::class);
        $this->writer->beginTransaction();
        $this->writer->executeStatement('SELECT 1');
        $this->assertNull($holds->oldest(), 'open, but it appended nothing');

        $this->appendOn($this->writer);
        $this->writer->executeStatement('SELECT pg_sleep(1.1)');
        $this->reader->beginTransaction();
        $this->appendOn($this->reader);
        $hold = $holds->oldest();

        $this->assertNotNull($hold);
        $this->assertSame($this->writer->fetchOne('SELECT pg_backend_pid()'), $hold->databaseProcess);
        $this->assertGreaterThanOrEqual(1, $hold->openForSeconds);

        $this->writer->rollBack();
        $this->reader->rollBack();
        $this->assertNull($holds->oldest());
    }

    private function bound(): int
    {
        return (new DbalEventLogBound($this->reader))->read();
    }

    private function appendOn(Connection $connection): void
    {
        (new DbalEventStore($connection, $this->service(DomainEventSerializer::class), $this->rowSecurity()))
            ->append(new SessionStarted(Uuid::generate(), Uuid::generate()))
        ;
    }

    private function giveOut(int $last): void
    {
        $this->owner->executeStatement("SELECT setval('event_store_sequence_seq', ?)", [$last]);
    }
}
