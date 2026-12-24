<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Shared\Persistence\Fixtures;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Override;

/**
 * An ORM query builder that reports the first DQL text read off it. A clone reports nothing: it is derived
 * from a builder, not authored by the repository.
 *
 * @internal
 */
final class ReadRecordingOrmQueryBuilder extends QueryBuilder
{
    private ?int $slot;

    public function __construct(EntityManagerInterface $entityManager, private readonly QueryTextReads $reads)
    {
        parent::__construct($entityManager);

        $this->slot = $reads->builderCreated();
    }

    #[Override]
    public function __clone()
    {
        parent::__clone();

        $this->slot = null;
    }

    #[Override]
    public function getDQL(): string
    {
        $dql = parent::getDQL();

        if (null !== $this->slot) {
            $this->reads->record($this->slot, $dql);
        }

        return $dql;
    }
}
