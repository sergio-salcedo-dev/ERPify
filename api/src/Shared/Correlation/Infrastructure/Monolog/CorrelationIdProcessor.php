<?php

declare(strict_types=1);

namespace Erpify\Shared\Correlation\Infrastructure\Monolog;

use Erpify\Shared\Correlation\Application\CorrelationContext;
use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;
use Override;

/**
 * Puts the correlation id of the unit of work in flight on every log record, under `extra.correlation_id`.
 *
 * `extra`, not `context`: the context is the emitter's statement and several of them are pinned key by
 * key, while `extra` is where a processor says what was true of the process when the record was written.
 * A record whose emitter already names a `correlation_id` in its context carries the same value twice.
 */
final readonly class CorrelationIdProcessor implements ProcessorInterface
{
    public const string EXTRA_KEY = 'correlation_id';

    public function __construct(private CorrelationContext $correlation)
    {
    }

    #[Override]
    public function __invoke(LogRecord $record): LogRecord
    {
        $record->extra[self::EXTRA_KEY] = $this->correlation->current();

        return $record;
    }
}
