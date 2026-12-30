<?php

declare(strict_types=1);

namespace Erpify\Shared\Event\Domain\Exception;

use Erpify\Shared\ErrorContract\Domain\Exception\DomainException;
use Throwable;

/**
 * An `event_store` row holds a value that breaks its column's storage contract — e.g. a non-numeric
 * `sequence` / `aggregate_version` where the schema guarantees an integer. Marker-less on purpose:
 * corrupt log data is an actionable server fault that must reach Sentry as a 500, never a client 4xx.
 */
final class CorruptEventStoreRow extends DomainException
{
    public static function nonNumericColumn(string $column): self
    {
        return new self(
            type: 'corrupt-event-store-row',
            title: \sprintf('The event_store column "%s" holds a non-numeric value.', $column),
            context: ['column' => $column],
        );
    }

    public static function nonObjectColumn(string $column, int $sequence): self
    {
        return new self(
            type: 'corrupt-event-store-row',
            title: \sprintf('The event_store column "%s" of row %d does not hold a JSON object.', $column, $sequence),
            context: ['column' => $column, 'sequence' => $sequence],
        );
    }

    public static function withoutOrganization(string $eventName, int $sequence): self
    {
        return new self(
            type: 'corrupt-event-store-row',
            title: \sprintf('The stored "%s" of row %d names no organization.', $eventName, $sequence),
            context: ['event_name' => $eventName, 'sequence' => $sequence],
        );
    }

    /**
     * Which row it is, for whoever has to repair it. Only a domain exception is quoted and kept: any other may carry a
     * value of the payload, and this is logged.
     */
    public static function unreadable(string $eventName, int $eventVersion, int $sequence, Throwable $why): self
    {
        return new self(
            type: 'corrupt-event-store-row',
            title: \sprintf(
                'The stored "%s" (v%d) of row %d cannot be read: %s',
                $eventName,
                $eventVersion,
                $sequence,
                $why instanceof DomainException ? $why->title() : $why::class,
            ),
            context: ['event_name' => $eventName, 'event_version' => $eventVersion, 'sequence' => $sequence],
            previous: $why instanceof DomainException ? $why : null,
        );
    }

    public static function malformedPayloadMember(string $eventName, string $member, string $expected): self
    {
        return new self(
            type: 'corrupt-event-store-row',
            title: \sprintf(
                'The stored "%s" payload member "%s" is not %s.',
                $eventName,
                $member,
                $expected,
            ),
            context: ['event_name' => $eventName, 'member' => $member, 'expected' => $expected],
        );
    }
}
