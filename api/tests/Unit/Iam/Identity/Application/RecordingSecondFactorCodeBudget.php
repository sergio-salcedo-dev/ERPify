<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Application;

use Erpify\Iam\Identity\Application\SecondFactorCodeBudget;
use Erpify\Shared\ErrorContract\Domain\Exception\RateLimitExceeded;
use Override;

/**
 * Records every identity a code budget was spent for, and refuses once a test says the budget is spent.
 *
 * @internal
 */
final class RecordingSecondFactorCodeBudget implements SecondFactorCodeBudget
{
    /** @var list<string> */
    public array $spentFor = [];

    public function __construct(private readonly ?RateLimitExceeded $refusal = null)
    {
    }

    #[Override]
    public function spend(string $identityId): void
    {
        if ($this->refusal instanceof RateLimitExceeded) {
            throw $this->refusal;
        }

        $this->spentFor[] = $identityId;
    }
}
