<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Documents\Document\Application\Scanning;

use Erpify\Documents\Document\Domain\Scanning\ScannerCondition;
use Erpify\Documents\Document\Domain\Scanning\StandingCondition;
use Erpify\Documents\Document\Domain\Scanning\StandingConditions;
use Override;

/**
 * @internal
 */
final class InMemoryStandingConditions implements StandingConditions
{
    /** @var array<string, StandingCondition> */
    private array $standing = [];

    #[Override]
    public function find(ScannerCondition $condition): ?StandingCondition
    {
        return $this->standing[$condition->value] ?? null;
    }

    #[Override]
    public function keep(ScannerCondition $condition, StandingCondition $standing): void
    {
        $this->standing[$condition->value] = $standing;
    }

    #[Override]
    public function forget(ScannerCondition $condition): void
    {
        unset($this->standing[$condition->value]);
    }
}
