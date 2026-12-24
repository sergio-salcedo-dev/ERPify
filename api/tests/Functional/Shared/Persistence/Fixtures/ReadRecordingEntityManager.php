<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Shared\Persistence\Fixtures;

use Doctrine\ORM\Decorator\EntityManagerDecorator;
use Doctrine\ORM\EntityManagerInterface;
use Override;

/**
 * The real entity manager, except that each query builder it hands out reports the first DQL text read off
 * it.
 *
 * @internal
 */
final class ReadRecordingEntityManager extends EntityManagerDecorator
{
    public function __construct(EntityManagerInterface $wrapped, private readonly QueryTextReads $reads)
    {
        parent::__construct($wrapped);
    }

    #[Override]
    public function createQueryBuilder(): ReadRecordingOrmQueryBuilder
    {
        return new ReadRecordingOrmQueryBuilder($this->wrapped, $this->reads);
    }
}
