<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Shared\Images\Fixtures;

use Closure;
use Erpify\Shared\Persistence\Application\TransactionManager;
use Override;

/**
 * The real transaction manager, except that something looks at the end of each unit of work, after its operation and
 * before its commit: what another connection sees then is what an unfinished unit leaves visible.
 *
 * @internal
 */
final readonly class ObservedTransactionManager implements TransactionManager
{
    /**
     * @param Closure(): void $look
     */
    public function __construct(private TransactionManager $inner, private Closure $look)
    {
    }

    /**
     * @template T
     *
     * @param callable(): T $operation
     *
     * @return T
     */
    #[Override]
    public function transactional(callable $operation): mixed
    {
        return $this->inner->transactional(function () use ($operation): mixed {
            $result = $operation();
            ($this->look)();

            return $result;
        });
    }
}
