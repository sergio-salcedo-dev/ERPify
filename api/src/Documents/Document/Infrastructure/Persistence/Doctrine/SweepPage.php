<?php

declare(strict_types=1);

namespace Erpify\Documents\Document\Infrastructure\Persistence\Doctrine;

use Doctrine\DBAL\ArrayParameterType;
use Erpify\Shared\Uuid\Domain\Uuid;

/**
 * Where a sweep's list takes up again: after the last row it read, and without the organizations its run has set
 * aside. The clauses are spelled only when they say something, so the plan of a first page has no dead condition.
 */
final readonly class SweepPage
{
    /** @var array<string, string|list<string>> */
    public array $parameters;

    /** @var array<string, ArrayParameterType> */
    public array $types;

    public string $clause;

    /**
     * @param list<string> $exceptOrganizations
     */
    public function __construct(?string $afterId, array $exceptOrganizations)
    {
        $clause = '';
        $parameters = [];

        if (null !== $afterId) {
            Uuid::ensure($afterId);
            $clause .= ' AND id > CAST(:after AS UUID)';
            $parameters['after'] = \strtolower($afterId);
        }

        if ([] !== $exceptOrganizations) {
            $clause .= ' AND organization_id NOT IN (:set_aside)';
            $parameters['set_aside'] = $exceptOrganizations;
        }

        $this->clause = $clause;
        $this->parameters = $parameters;
        $this->types = [] === $exceptOrganizations ? [] : ['set_aside' => ArrayParameterType::STRING];
    }
}
