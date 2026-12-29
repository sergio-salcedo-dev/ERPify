<?php

declare(strict_types=1);

namespace Erpify\Documents\Document\Domain\Scanning;

/**
 * The scanner's conditions as one pass leaves them for the next, which another process may run after this one is gone.
 *
 * A store that refuses a write never fails the pass: it says so and answers what was kept for as long as it can.
 */
interface StandingConditions
{
    public function find(ScannerCondition $condition): ?StandingCondition;

    public function keep(ScannerCondition $condition, StandingCondition $standing): void;

    public function forget(ScannerCondition $condition): void;
}
