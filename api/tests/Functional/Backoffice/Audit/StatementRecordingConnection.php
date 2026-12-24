<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Backoffice\Audit;

use Doctrine\DBAL\Cache\QueryCacheProfile;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Result;
use LogicException;
use Override;

/**
 * A connection that runs every query on another one and keeps what it was asked to run.
 *
 * It opens nothing of its own: a repository built over it reads through the connection it wraps, so the reads
 * see that connection's open transaction, and a test can then put the exact statements to the planner.
 *
 * @phpstan-import-type WrapperParameterTypeArray from Connection
 */
final class StatementRecordingConnection extends Connection
{
    /** @var list<RecordedStatement> */
    private array $statements = [];

    private ?Connection $inner = null;

    public static function over(Connection $inner): self
    {
        $recording = new self($inner->getParams(), $inner->getDriver(), $inner->getConfiguration());
        $recording->inner = $inner;

        return $recording;
    }

    /**
     * @param list<mixed>|array<string, mixed> $params
     * @param WrapperParameterTypeArray        $types
     */
    #[Override]
    public function executeQuery(
        string $sql,
        array $params = [],
        array $types = [],
        ?QueryCacheProfile $qcp = null,
    ): Result {
        $this->statements[] = new RecordedStatement($sql, $params, $types);

        $inner = $this->inner ?? throw new LogicException('Build this connection with over().');

        return $inner->executeQuery($sql, $params, $types, $qcp);
    }

    /**
     * @return list<RecordedStatement>
     */
    public function statements(): array
    {
        return $this->statements;
    }
}
