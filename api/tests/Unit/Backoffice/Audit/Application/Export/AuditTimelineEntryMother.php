<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Backoffice\Audit\Application\Export;

use DateTimeImmutable;
use Erpify\Backoffice\Audit\Domain\AuditTimelineEntry;

/**
 * @internal
 */
final class AuditTimelineEntryMother
{
    public const string ID = '0190a001-0000-7000-8000-000000000001';

    public static function withAction(string $action): AuditTimelineEntry
    {
        return new AuditTimelineEntry(
            self::ID,
            new DateTimeImmutable('2026-03-01T12:00:00.123456+02:00'),
            'security',
            $action,
            'anonymous',
            null,
            null,
            null,
            null,
            false,
            false,
        );
    }

    /**
     * @SuppressWarnings("PHPMD.BooleanArgumentFlag")
     */
    public static function complete(bool $actorErased = false, bool $resourceErased = false): AuditTimelineEntry
    {
        return new AuditTimelineEntry(
            self::ID,
            new DateTimeImmutable('2026-03-01T12:00:00.123456+00:00'),
            'change',
            'BANK_UPDATED',
            'user',
            '11111111-1111-7111-8111-111111111111',
            '0190c000-0000-7000-8000-000000000000',
            'Bank',
            '22222222-2222-7222-8222-222222222222',
            $actorErased,
            $resourceErased,
        );
    }
}
