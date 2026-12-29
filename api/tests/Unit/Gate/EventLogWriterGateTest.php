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
 * nothing says so: the event is in the log and the read model never has it. So one method inserts into the log, and a
 * floor is taken before each call of it.
 *
 * It reads the source: SQL put together at runtime and a writer outside `api/src`, a migration or the fixtures of a
 * test among them, are not seen.
 *
 * @internal
 */
#[CoversNothing]
final class EventLogWriterGateTest extends TestCase
{
    private const string STORE = 'Shared/Event/Infrastructure/Persistence/DbalEventStore.php';

    private const string WRITES = '/INSERT\s+INTO\s+(?:public\.)?"?event_store\b|->insert\(\s*[\'"]event_store\b/i';

    private const string CALLS_THE_INSERT = '/\$this->insert\(/';

    private const string HOLDS_A_FLOOR_FIRST = '/\$this->bound->holdFloor\(\);'
        . '(?:(?!\$this->insert\().)*\$this->insert\(/s';

    #[Test]
    public function oneMethodInsertsIntoTheLog(): void
    {
        $this->assertSame([self::STORE => ['insert']], SourceMethods::matching(self::WRITES));
    }

    #[Test]
    public function aFloorIsHeldBeforeEachInsert(): void
    {
        $code = \iterator_to_array(SourceMethods::code())[self::STORE] ?? '';
        $calls = \preg_match_all(self::CALLS_THE_INSERT, $code);

        $this->assertGreaterThan(0, $calls);
        $this->assertSame($calls, \preg_match_all(self::HOLDS_A_FLOOR_FIRST, $code));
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
