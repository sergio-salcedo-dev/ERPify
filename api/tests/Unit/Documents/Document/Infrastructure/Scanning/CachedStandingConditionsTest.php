<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Documents\Document\Infrastructure\Scanning;

use DateTimeImmutable;
use Erpify\Documents\Document\Application\Scanning\WatchScanner;
use Erpify\Documents\Document\Infrastructure\Scanning\CachedStandingConditions;
use Erpify\Shared\Clock\Domain\SystemClock;
use Erpify\Tests\Double\Clock\FixedClock;
use Erpify\Tests\Double\Scanner\FakeMalwareScanner;
use Erpify\Tests\Functional\Shared\Persistence\Fixtures\RecordingLogger;
use Erpify\Tests\Support\PHPUnit\FreezeSystemClockExtension;
use Erpify\Tests\Unit\Documents\Document\Application\Scanning\CountedScanBacklog;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * What the passes of one process say of the scanner when the store between them takes no write: the conditions still
 * arrive, at their own intervals, and the refusal is said once.
 *
 * @internal
 */
#[CoversClass(CachedStandingConditions::class)]
final class CachedStandingConditionsTest extends TestCase
{
    private const string REFUSED = 'What the scanner was last seen doing cannot be stored; this process remembers it.';

    private const string DOWN = 'The malware scanner does not answer and documents wait for it.';

    private const string BACK = 'The malware scanner answers again.';

    private RecordingLogger $logger;

    private DateTimeImmutable $now;

    #[Override]
    protected function setUp(): void
    {
        FakeMalwareScanner::reset();
        $this->logger = new RecordingLogger();
        $this->now = SystemClock::now();
    }

    protected function tearDown(): void
    {
        FakeMalwareScanner::reset();
        FreezeSystemClockExtension::pin();
        parent::tearDown();
    }

    #[Test]
    public function anOutageNobodyCanStoreIsStillReportedAndTheRefusalIsSaidOnce(): void
    {
        $conditions = new CachedStandingConditions(new ReadOnlyCache(), $this->logger);

        $this->passes($conditions, 65);
        $this->assertSame([self::REFUSED, self::DOWN], $this->messages());
        $this->assertSame('error', $this->logger->records[0]['level'] ?? null);

        $this->passes($conditions, 1);
        $this->assertSame([self::REFUSED, self::DOWN, self::DOWN], $this->messages());
    }

    #[Test]
    public function anOutageStoredBeforeTheRefusalIsNotReportedAtEveryPass(): void
    {
        $reported = $this->now->modify('-61 minutes')->format(DATE_ATOM);
        $conditions = new CachedStandingConditions(new ReadOnlyCache(['silent' => [
            'since' => $reported,
            'seenAt' => $this->now->modify('-1 minute')->format(DATE_ATOM),
            'reportedAt' => $reported,
        ]]), $this->logger);

        $this->passes($conditions, 30);

        $this->assertSame([self::DOWN, self::REFUSED], $this->messages());
    }

    #[Test]
    public function anEndNobodyCanStoreIsSaidOnce(): void
    {
        $reported = $this->now->modify('-10 minutes')->format(DATE_ATOM);
        $conditions = new CachedStandingConditions(new ReadOnlyCache(['silent' => [
            'since' => $reported,
            'seenAt' => $this->now->modify('-1 minute')->format(DATE_ATOM),
            'reportedAt' => $reported,
        ]]), $this->logger);

        for ($pass = 0; $pass < 3; ++$pass) {
            $this->watch($conditions)->answered();
        }

        $this->assertSame([self::REFUSED, self::BACK], $this->messages());
    }

    #[Test]
    public function aStoreThatTakesWritesAgainIsWhatIsReadAndItsNextRefusalIsSaidToo(): void
    {
        $cache = new ReadOnlyCache();
        $conditions = new CachedStandingConditions($cache, $this->logger);
        $this->passes($conditions, 2);

        $cache->refuses = false;
        $this->passes($conditions, 2);
        // Another process, which holds nothing but what was stored.
        $this->passes(new CachedStandingConditions($cache, $this->logger), 2);
        $this->assertSame([self::REFUSED, self::DOWN], $this->messages());

        $this->passes($conditions, 1);
        $this->assertSame([self::REFUSED, self::DOWN], $this->messages(), 'what the other process stored is read');

        $cache->refuses = true;
        $this->passes($conditions, 2);
        $this->assertSame([self::REFUSED, self::DOWN, self::REFUSED], $this->messages());
    }

    private function passes(CachedStandingConditions $conditions, int $count): void
    {
        for ($pass = 0; $pass < $count; ++$pass) {
            $this->watch($conditions)->silent();
            $this->now = $this->now->modify('+1 minute');
        }
    }

    private function watch(CachedStandingConditions $conditions): WatchScanner
    {
        $clock = new FixedClock($this->now);
        SystemClock::set($clock);

        return new WatchScanner(
            new FakeMalwareScanner(),
            new CountedScanBacklog(waiting: 1),
            $conditions,
            $clock,
            $this->logger,
        );
    }

    /**
     * @return list<string>
     */
    private function messages(): array
    {
        return \array_column($this->logger->records, 'message');
    }
}
