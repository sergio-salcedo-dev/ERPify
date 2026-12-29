<?php

declare(strict_types=1);

namespace Erpify\Organization\Organization\Domain\Exception;

use Erpify\Shared\ErrorContract\Domain\Exception\DomainException;

/**
 * Another organization was refused because this installation could not keep its rows apart from those of the ones it
 * holds.
 *
 * Marker-less by design: only the host provisions organizations, so no request answers it.
 */
final class InstallationNotIsolated extends DomainException
{
    /**
     * @param non-empty-list<string> $debts what is owed, a sentence each, naming tables and routes and no person
     */
    public function __construct(public readonly array $debts)
    {
        parent::__construct(
            type: 'installation-not-isolated',
            title: 'This installation cannot hold another organization yet.',
        );
    }
}
