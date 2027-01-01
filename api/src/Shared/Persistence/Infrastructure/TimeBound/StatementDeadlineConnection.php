<?php

declare(strict_types=1);

namespace Erpify\Shared\Persistence\Infrastructure\TimeBound;

use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;
use Erpify\Shared\Persistence\Application\TimeRanOut;
use Override;

/**
 * Tells PostgreSQL, ahead of a statement, how long it may wait and run under {@see StatementDeadline}. Every statement
 * that does work is told, because a pass of an erasure is several of them and a bound told once would be granted again
 * to each.
 *
 * The settings are the transaction's (`SET LOCAL`) and end with it, so no later work of a worker inherits them. Without
 * a bound nothing is sent.
 */
final class StatementDeadlineConnection extends AbstractConnectionMiddleware
{
    /** The one kind of statement an aborted transaction accepts, so nothing may be sent ahead of it. */
    private const string UNWINDS = '/^\s*ROLLBACK\b/i';

    /**
     * What opens and closes a nested transaction, and the settings the row-level security sends ahead of them. DBAL
     * counts the level before it sends the savepoint, so refusing any of these for want of time leaves open a level
     * nobody undoes. None waits or touches a row, and the next statement that does, or the commit, is refused.
     */
    private const string PREPARES = '/^\s*(?:(?:SAVEPOINT|RELEASE|SET)\b[^;]*(?:;\s*|$))+$/i';

    /** @var array<string, int> what the transaction is known to hold */
    private array $held = [];

    public function __construct(Connection $connection, private readonly StatementDeadline $deadline)
    {
        parent::__construct($connection);
    }

    #[Override]
    public function prepare(string $sql): Statement
    {
        return new StatementDeadlineStatement(parent::prepare($sql), fn () => $this->tell($sql));
    }

    #[Override]
    public function query(string $sql): Result
    {
        $this->tell($sql);

        return parent::query($sql);
    }

    #[Override]
    public function exec(string $sql): int|string
    {
        $this->tell($sql);

        return parent::exec($sql);
    }

    #[Override]
    public function beginTransaction(): void
    {
        $this->held = [];

        parent::beginTransaction();
    }

    /**
     * A bound the work outlived after its last statement is found here, or it would be told nothing changed over an act
     * that stands. The refusal undoes the transaction itself: DBAL counts one whose commit raised as ended.
     */
    #[Override]
    public function commit(): void
    {
        try {
            $this->deadline->ensureSomeIsLeft();
        } catch (TimeRanOut $timeRanOut) {
            parent::rollBack();

            throw $timeRanOut;
        }

        parent::commit();
    }

    private function tell(string $sql): void
    {
        if (1 === \preg_match(self::UNWINDS, $sql)) {
            // A rollback to a savepoint undoes the settings sent after it.
            $this->held = [];

            return;
        }

        if (1 === \preg_match(self::PREPARES, $sql)) {
            return;
        }

        $settings = $this->deadline->settings();

        if ([] === $settings || $settings === $this->held) {
            return;
        }

        parent::exec(\implode('; ', \array_map(
            static fn (string $name, int $milliseconds): string => \sprintf('SET LOCAL %s = %d', $name, $milliseconds),
            \array_keys($settings),
            $settings,
        )));
        $this->held = $settings;
    }
}
