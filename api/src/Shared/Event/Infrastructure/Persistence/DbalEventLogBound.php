<?php

declare(strict_types=1);

namespace Erpify\Shared\Event\Infrastructure\Persistence;

use Doctrine\DBAL\Connection;
use Erpify\Shared\Event\Application\EventLogHold;
use Erpify\Shared\Event\Application\EventLogHoldReader;
use LogicException;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * How far the log can be read without passing an event that is not visible yet.
 *
 * An event takes its `sequence` when it is inserted and is seen when its transaction commits, so a later one may be
 * seen first, and a projection that went past the gap would never come back for it. A writer therefore holds, from
 * before its event is numbered to the end of its transaction, a shared advisory lock whose key is the last `sequence`
 * given out by then: whatever it inserts comes after that floor. {@see read()} takes the last `sequence` given out
 * and THEN looks for floors. A writer whose floor it does not find has either ended, and its events are visible to
 * the next statement, or not inserted yet, and its events come after the number just read. The floors are shared, so
 * no writer waits.
 *
 * It asks three things of the callers and of the table:
 * - the page is read by a statement after {@see read()}, under READ COMMITTED: an older snapshot could miss an event
 *   whose floor was gone when the floors were looked for. {@see read()} refuses any other isolation;
 * - the insert takes the floor itself ({@see HOLD}), so no event is numbered before its floor is held;
 * - the sequence gives out its numbers one by one (`CACHE 1`): a session with a reserve would insert below its floor.
 */
#[AsAlias(EventLogHoldReader::class)]
final readonly class DbalEventLogBound implements EventLogHoldReader
{
    /**
     * The floors have the first of the two halves of a two-part key to themselves: those of the application's other
     * locks have one part, which `pg_locks` tells apart in `objsubid`. The high bits of the floor are added to it,
     * since each part has 32.
     */
    private const int LOCK_CLASS = 1163284301;

    private const int LOCK_CLASSES = 65536;

    /**
     * The last `sequence` given out, 0 for none. Asked of the function, which takes the lock of the sequence's page: to
     * log it, `nextval` writes a number up to 32 ahead in that page and then puts the right one back, and a `SELECT` of
     * `last_value` can read the first.
     */
    private const string LAST = "(SELECT COALESCE(pg_sequence_last_value('event_store_sequence_seq'::regclass), 0) "
        . 'AS last OFFSET 0)';

    /**
     * Takes the floor of an event inside the statement that inserts it, as one more source of its row: PostgreSQL has
     * the row of every source before it gives out the `sequence` of the new one.
     */
    public const string HOLD = '(SELECT pg_advisory_xact_lock_shared(CAST(' . self::LOCK_CLASS
        . ' + (given.last >> 31) AS INTEGER), CAST(given.last & 2147483647 AS INTEGER)) FROM ' . self::LAST
        . ' given OFFSET 0)';

    private const string FLOOR = '(((l.classid::bigint - CAST(:class AS BIGINT)) << 31) + l.objid::bigint)';

    private const string FLOORS = "FROM pg_locks l WHERE l.locktype = 'advisory' AND l.mode = 'ShareLock' "
        . 'AND l.granted AND l.objsubid = 2 AND l.classid >= CAST(:class AS BIGINT) '
        . 'AND l.classid < CAST(:class AS BIGINT) + ' . self::LOCK_CLASSES
        . ' AND l.database = (SELECT oid FROM pg_database WHERE datname = current_database())';

    public function __construct(private Connection $connection)
    {
    }

    /**
     * The events of the transaction in course are visible to it, so its own floors hold nothing back.
     *
     * Each floor is compared with the last `sequence` given out, which changes no answer and fixes the order: they
     * cannot be looked for until it has been read. A prepared transaction has no process, and its floors count.
     *
     * 0 for a sequence that restarted, at whatever number, until it gives one out.
     */
    public function read(): int
    {
        $row = $this->connection->fetchAssociative(
            "SELECT given.last, floors.lowest, current_setting('transaction_isolation') AS isolation FROM "
            . self::LAST . ' given CROSS JOIN LATERAL (SELECT MIN(LEAST(' . self::FLOOR . ', given.last)) AS lowest '
            . self::FLOORS . ' AND l.pid IS DISTINCT FROM pg_backend_pid()) floors',
            ['class' => self::LOCK_CLASS],
        );
        $last = \is_array($row) ? $row['last'] ?? null : null;

        if (!\is_array($row) || !\is_numeric($last)) {
            throw new LogicException('The sequence of the event log cannot be read.');
        }

        if ('read committed' !== ($row['isolation'] ?? null)) {
            throw new LogicException('The event log is projected under READ COMMITTED alone.');
        }

        $lowest = $row['lowest'] ?? null;

        return \is_numeric($lowest) ? (int) $lowest : (int) $last;
    }

    /**
     * PostgreSQL tells a role how long only its own transactions have been open, so one of another role is not here.
     */
    #[Override]
    public function oldest(): ?EventLogHold
    {
        $row = $this->connection->fetchAssociative(
            'SELECT a.pid, CAST(EXTRACT(EPOCH FROM clock_timestamp() - a.xact_start) AS INTEGER) AS seconds '
            . 'FROM pg_stat_activity a WHERE a.xact_start IS NOT NULL AND a.pid IN (SELECT l.pid ' . self::FLOORS . ') '
            . 'ORDER BY a.xact_start LIMIT 1',
            ['class' => self::LOCK_CLASS],
        );

        if (!\is_array($row) || !\is_numeric($row['pid'] ?? null) || !\is_numeric($row['seconds'] ?? null)) {
            return null;
        }

        return new EventLogHold((int) $row['pid'], (int) $row['seconds']);
    }
}
