<?php

declare(strict_types=1);

namespace Erpify\Organization\Organization\Domain\Exception;

use Erpify\Shared\ErrorContract\Domain\Exception\DomainException;

/**
 * Only the first organization of an installation may be created with nobody to administer it.
 *
 * Marker-less by design: only the host provisions organizations, so no request answers it.
 */
final class FirstAdministratorRequired extends DomainException
{
    public function __construct()
    {
        parent::__construct(
            type: 'first-administrator-required',
            title: 'Every organization after the first is created with the address of its first administrator.',
        );
    }
}
