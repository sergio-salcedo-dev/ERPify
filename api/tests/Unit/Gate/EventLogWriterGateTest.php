<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Gate;

use Erpify\Tests\Support\SourceMethods;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * An event inserted by a transaction that holds no floor can be committed below one a projection already passed, and
 * nothing says so: the event is in the log and the read model never has it. So one method inserts into the log, and its
 * statement takes the floor.
 *
 * The number the floor is made of comes from `pg_sequence_last_value()` and from nothing else: a `SELECT` on the
 * sequence can read one ahead of the last given out, and no test can wait for that to happen.
 *
 * It reads the source. A table named by anything but a literal is not resolved, so an insert whose table is not one is
 * refused whatever it writes to. SQL put together in another way and a writer outside `api/src`, a migration or the
 * fixtures of a test among them, are not seen.
 *
 * @internal
 */
#[CoversNothing]
final class EventLogWriterGateTest extends TestCase
{
    private const string STORE = 'Shared/Event/Infrastructure/Persistence/DbalEventStore.php';

    private const string WRITES = '/INSERT\s+INTO\s+(?:public\.)?"?event_store\b|->insert\(\s*[\'"]event_store\b/i';

    private const string WRITES_TO_AN_UNNAMED_TABLE = '/INSERT\s+INTO\s+(?:[\'"]\s*\.|%|\{|\$)|'
        . '->insert\(\s*(?:self|static)::/i';

    private const string READS_THE_SEQUENCE = '/(?:FROM|JOIN)\s+(?:public\.)?"?event_store_sequence_seq\b/i';

    private const string WRITES_WITH_A_FLOOR = '/INSERT INTO event_store (?:(?!ON CONFLICT).)*'
        . 'CROSS JOIN \' \. DbalEventLogBound::HOLD \. \'.*ON CONFLICT/s';

    #[Test]
    public function oneMethodInsertsIntoTheLog(): void
    {
        $this->assertSame([self::STORE => ['insert']], SourceMethods::matching(self::WRITES));
    }

    #[Test]
    public function theInsertTakesTheFloorOfItsEvent(): void
    {
        $this->assertSame([self::STORE => ['insert']], SourceMethods::matching(self::WRITES_WITH_A_FLOOR));
    }

    #[Test]
    public function noInsertHidesItsTable(): void
    {
        $this->assertSame([], SourceMethods::filesMatching(self::WRITES_TO_AN_UNNAMED_TABLE));
        $this->assertMatchesRegularExpression(
            self::WRITES_TO_AN_UNNAMED_TABLE,
            "'INSERT INTO ' . self::TABLE . ' (id)'",
        );
        $this->assertMatchesRegularExpression(self::WRITES_TO_AN_UNNAMED_TABLE, "'INSERT INTO %s (id)'");
        $this->assertMatchesRegularExpression(self::WRITES_TO_AN_UNNAMED_TABLE, '$db->insert(self::TABLE, $row)');
    }

    #[Test]
    public function nothingSelectsFromTheSequence(): void
    {
        $this->assertSame([], SourceMethods::filesMatching(self::READS_THE_SEQUENCE));
        $this->assertMatchesRegularExpression(
            self::READS_THE_SEQUENCE,
            'SELECT last_value FROM event_store_sequence_seq',
        );
    }

    #[DataProvider('provideAWriterIsRecognisedCases')]
    #[Test]
    public function aWriterIsRecognised(string $code): void
    {
        $this->assertMatchesRegularExpression(self::WRITES, $code);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideAWriterIsRecognisedCases(): iterable
    {
        yield 'SQL' => ["'INSERT INTO event_store (event_id) VALUES (?)'"];
        yield 'SQL over two lines' => ["insert\n  into public.event_store select 1"];
        yield 'the method of DBAL' => ["\$connection->insert('event_store', \$row)"];
    }
}
