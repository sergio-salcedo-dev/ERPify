<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Domain;

use DateTimeImmutable;

/**
 * The sign-in lockouts of one person that nobody has dealt with: how many there are, when the latest tripped, and its
 * ordinal, which is what dealing with them discharges. `$latestAt` is `null` when it is not known.
 */
final readonly class OwedLockouts
{
    public function __construct(
        public int $latestOrdinal,
        public int $count,
        public ?DateTimeImmutable $latestAt,
    ) {
    }
}
