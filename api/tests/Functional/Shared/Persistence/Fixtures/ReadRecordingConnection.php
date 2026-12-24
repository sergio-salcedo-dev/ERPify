<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Shared\Persistence\Fixtures;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Query\QueryBuilder;
use Override;

/**
 * A second connection to the database of the one it is built from, whose query builders report each SQL text
 * read off them.
 *
 * @internal
 */
final class ReadRecordingConnection extends Connection
{
    private ?QueryTextReads $reads = null;

    public static function like(Connection $connection, QueryTextReads $reads): self
    {
        $recording = new self($connection->getParams(), $connection->getDriver(), $connection->getConfiguration());
        $recording->reads = $reads;

        return $recording;
    }

    #[Override]
    public function createQueryBuilder(): QueryBuilder
    {
        return $this->reads instanceof QueryTextReads
            ? new ReadRecordingDbalQueryBuilder($this, $this->reads)
            : parent::createQueryBuilder();
    }
}
