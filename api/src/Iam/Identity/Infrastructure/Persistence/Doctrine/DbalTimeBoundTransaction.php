<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Persistence\Doctrine;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Erpify\Iam\Identity\Application\TimeBoundTransaction;
use Erpify\Iam\Identity\Domain\Exception\RemovalTimedOut;
use Erpify\Shared\Persistence\Application\TransactionManager;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Throwable;

/**
 * Bounds every wait for a lock and every statement of the transaction. The bounds end with it (`set_config(…, true)`
 * is `SET LOCAL`), so no later work of a worker inherits them.
 */
#[AsAlias(TimeBoundTransaction::class)]
final readonly class DbalTimeBoundTransaction implements TimeBoundTransaction
{
    public const int LOCK_TIMEOUT_MILLISECONDS = 5_000;

    /** The browser gives up on a request after 30 s, and no single pass may use that up. */
    public const int STATEMENT_TIMEOUT_MILLISECONDS = 10_000;

    /** What PostgreSQL answers when `lock_timeout` and `statement_timeout` expire. */
    private const array EXPIRED = ['55P03', '57014'];

    public function __construct(
        private Connection $connection,
        private TransactionManager $transactionManager,
        private int $lockTimeoutMilliseconds = self::LOCK_TIMEOUT_MILLISECONDS,
        private int $statementTimeoutMilliseconds = self::STATEMENT_TIMEOUT_MILLISECONDS,
    ) {
    }

    #[Override]
    public function run(callable $work): mixed
    {
        try {
            return $this->transactionManager->transactional(function () use ($work): mixed {
                $this->connection->fetchOne(
                    "SELECT set_config('lock_timeout', :lock, true), set_config('statement_timeout', :statement, true)",
                    [
                        'lock' => $this->lockTimeoutMilliseconds . 'ms',
                        'statement' => $this->statementTimeoutMilliseconds . 'ms',
                    ],
                );

                return $work();
            });
        } catch (Throwable $throwable) {
            throw $this->saysTheTimeRanOut($throwable) ? new RemovalTimedOut($throwable) : $throwable;
        }
    }

    /** Whoever ran the statement may have wrapped what the driver raised. */
    private function saysTheTimeRanOut(Throwable $throwable): bool
    {
        for ($cause = $throwable; $cause instanceof Throwable; $cause = $cause->getPrevious()) {
            if ($cause instanceof DriverException && \in_array($cause->getSQLState(), self::EXPIRED, true)) {
                return true;
            }
        }

        return false;
    }
}
