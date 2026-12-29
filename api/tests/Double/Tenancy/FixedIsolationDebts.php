<?php

declare(strict_types=1);

namespace Erpify\Tests\Double\Tenancy;

use Erpify\Shared\Tenancy\Application\IsolationDebts;
use Override;

/**
 * An installation that owes what it is told, counting how often it was asked.
 *
 * @internal
 */
final class FixedIsolationDebts implements IsolationDebts
{
    public int $asked = 0;

    /** @var list<string> */
    private readonly array $debts;

    public function __construct(string ...$debts)
    {
        $this->debts = \array_values($debts);
    }

    #[Override]
    public function outstanding(): array
    {
        ++$this->asked;

        return $this->debts;
    }
}
