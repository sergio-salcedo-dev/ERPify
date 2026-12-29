<?php

declare(strict_types=1);

namespace Erpify\Organization\Organization\Domain\Exception;

use Erpify\Shared\ErrorContract\Domain\Exception\DomainException;

/**
 * An organization of the installation already goes by that name, case, accents and spacing aside. A person of two
 * organizations tells them apart by it.
 *
 * Marker-less by design: only the host provisions organizations, so no request answers it.
 */
final class OrganizationNameTaken extends DomainException
{
    public function __construct()
    {
        parent::__construct(
            type: 'organization-name-taken',
            title: 'Another organization of this installation has that name. Choose one that tells the two apart, '
                . 'such as the name with its city.',
        );
    }
}
