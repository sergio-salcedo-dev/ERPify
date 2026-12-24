<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Shared\Persistence\Fixtures;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Query\QueryBuilder;
use Override;

/**
 * A DBAL query builder that reports each SQL text read off it.
 *
 * @internal
 */
final class ReadRecordingDbalQueryBuilder extends QueryBuilder
{
    public function __construct(Connection $connection, private readonly QueryTextReads $reads)
    {
        parent::__construct($connection);
    }

    #[Override]
    public function getSQL(): string
    {
        $sql = parent::getSQL();
        $this->reads->record($sql);

        return $sql;
    }
}
