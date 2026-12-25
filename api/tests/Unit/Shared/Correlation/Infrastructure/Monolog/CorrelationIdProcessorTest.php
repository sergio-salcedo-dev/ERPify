<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Shared\Correlation\Infrastructure\Monolog;

use DateTimeImmutable;
use Erpify\Shared\Correlation\Infrastructure\Monolog\CorrelationIdProcessor;
use Erpify\Tests\Double\Correlation\FixedCorrelationContext;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(CorrelationIdProcessor::class)]
final class CorrelationIdProcessorTest extends TestCase
{
    #[Test]
    public function itAddsTheCurrentIdToExtraAndLeavesTheEmittersContextAlone(): void
    {
        $record = new LogRecord(
            new DateTimeImmutable('2017-03-08T14:22:37+00:00'),
            'messenger',
            Level::Warning,
            'Error thrown while handling message {class}.',
            ['class' => 'App\Message'],
            ['host' => 'worker-1'],
        );

        $processed = (new CorrelationIdProcessor(new FixedCorrelationContext()))($record);

        $this->assertSame(['class' => 'App\Message'], $processed->context);
        $this->assertSame(
            ['host' => 'worker-1', 'correlation_id' => FixedCorrelationContext::ID],
            $processed->extra,
        );
    }
}
