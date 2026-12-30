<?php

declare(strict_types=1);

namespace Erpify\Shared\Persistence\Infrastructure\TimeBound;

use Doctrine\DBAL\Exception\DriverException;
use Erpify\Shared\Persistence\Application\TimeBound;
use Erpify\Shared\Persistence\Application\TimeBoundTransaction;
use Erpify\Shared\Persistence\Application\TimeRanOut;
use Erpify\Shared\Persistence\Application\TransactionManager;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Throwable;

/**
 * Starts the clock and tells what its end raised. {@see StatementDeadlineConnection} is what holds each statement to
 * it.
 */
#[AsAlias(TimeBoundTransaction::class)]
final readonly class DbalTimeBoundTransaction implements TimeBoundTransaction
{
    /** What PostgreSQL answers when `lock_timeout` and `statement_timeout` expire. */
    private const array EXPIRED = ['55P03', '57014'];

    public function __construct(
        private StatementDeadline $deadline,
        private TransactionManager $transactionManager,
    ) {
    }

    #[Override]
    public function run(TimeBound $bound, callable $work): mixed
    {
        try {
            return $this->deadline->during(
                $bound,
                fn (): mixed => $this->transactionManager->transactional($work),
            );
        } catch (Throwable $throwable) {
            throw $this->saysTheTimeRanOut($throwable) ? new TimeRanOut($throwable) : $throwable;
        }
    }

    /** Whoever ran the statement may have wrapped what was raised. */
    private function saysTheTimeRanOut(Throwable $throwable): bool
    {
        for ($cause = $throwable; $cause instanceof Throwable; $cause = $cause->getPrevious()) {
            if ($cause instanceof TimeRanOut) {
                return true;
            }

            if ($cause instanceof DriverException && \in_array($cause->getSQLState(), self::EXPIRED, true)) {
                return true;
            }
        }

        return false;
    }
}
