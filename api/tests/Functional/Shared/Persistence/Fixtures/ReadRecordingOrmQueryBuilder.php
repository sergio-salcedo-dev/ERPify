<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Shared\Persistence\Fixtures;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Override;

/**
 * An ORM query builder that reports each DQL text read off it.
 *
 * @internal
 */
final class ReadRecordingOrmQueryBuilder extends QueryBuilder
{
    public function __construct(EntityManagerInterface $entityManager, private readonly QueryTextReads $reads)
    {
        parent::__construct($entityManager);
    }

    #[Override]
    public function getDQL(): string
    {
        $dql = parent::getDQL();
        $this->reads->record($dql);

        return $dql;
    }
}
