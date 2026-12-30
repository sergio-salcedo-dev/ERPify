<?php

declare(strict_types=1);

namespace Erpify\Shared\Audit\Application;

/**
 * What a trail holds of one actor before anything is erased: how many rows, and of how many organizations. Rows of no
 * organization are counted among the first only.
 */
final readonly class ActorTrail
{
    public function __construct(
        public int $rows,
        public int $organizations,
    ) {
    }
}
