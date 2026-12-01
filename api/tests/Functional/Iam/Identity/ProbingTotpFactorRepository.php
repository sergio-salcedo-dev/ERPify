<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Identity;

use Closure;
use Erpify\Iam\Identity\Domain\Entity\TotpFactor;
use Erpify\Iam\Identity\Domain\Enum\SecondFactorState;
use Erpify\Iam\Identity\Domain\Repository\TotpFactorRepository;
use Override;

/**
 * The real {@see TotpFactorRepository}, with a hook right after the statement that takes the factor's row lock. A
 * second transaction cannot be made to race this one inside a single PHPUnit process (no `pcntl`, no asynchronous
 * `pgsql`), so the claim "two requests cannot both spend one recovery code" is asked in the form a contender would
 * meet it: while this transaction decides, the row is held, and a second connection asking for it is refused.
 *
 * @internal
 */
final readonly class ProbingTotpFactorRepository implements TotpFactorRepository
{
    /**
     * @param Closure(): void $afterLock runs immediately after the locked read, while the lock it took is held
     */
    public function __construct(
        private TotpFactorRepository $inner,
        private Closure $afterLock,
    ) {
    }

    #[Override]
    public function save(TotpFactor $factor): void
    {
        $this->inner->save($factor);
    }

    #[Override]
    public function remove(TotpFactor $factor): void
    {
        $this->inner->remove($factor);
    }

    #[Override]
    public function findByUserIdForUpdate(string $userId): ?TotpFactor
    {
        $factor = $this->inner->findByUserIdForUpdate($userId);
        ($this->afterLock)();

        return $factor;
    }

    #[Override]
    public function hasEnabledFactor(string $userId): bool
    {
        return $this->inner->hasEnabledFactor($userId);
    }

    #[Override]
    public function stateOf(string $userId): SecondFactorState
    {
        return $this->inner->stateOf($userId);
    }
}
