<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Shared\Persistence\Fixtures;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Query\QueryBuilder;
use Override;

/**
 * A DBAL query builder that reports the first SQL text read off it. A clone reports nothing: it is derived
 * from a builder, not authored by the repository.
 *
 * @internal
 */
final class ReadRecordingDbalQueryBuilder extends QueryBuilder
{
    private ?int $slot;

    public function __construct(Connection $connection, private readonly QueryTextReads $reads)
    {
        parent::__construct($connection);

        $this->slot = $reads->builderCreated();
    }

    #[Override]
    public function __clone()
    {
        parent::__clone();

        $this->slot = null;
    }

    #[Override]
    public function getSQL(): string
    {
        $sql = parent::getSQL();

        if (null !== $this->slot) {
            $this->reads->record($this->slot, $sql);
        }

        return $sql;
    }
}
