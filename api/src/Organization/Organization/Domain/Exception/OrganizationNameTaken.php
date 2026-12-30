<?php

declare(strict_types=1);

namespace Erpify\Organization\Organization\Domain\Exception;

use Erpify\Organization\Organization\Domain\OrganizationNameLikeness;
use Erpify\Shared\ErrorContract\Domain\Exception\DomainException;

/**
 * The name is too close to that of another organization of the installation ({@see OrganizationNameLikeness}). A person
 * of two organizations tells them apart by it.
 *
 * Marker-less by design: only the host provisions organizations, so no request answers it.
 */
final class OrganizationNameTaken extends DomainException
{
    public function __construct()
    {
        parent::__construct(
            type: 'organization-name-taken',
            title: 'That name is too close to that of another organization here. Choose one that tells the two apart, '
                . 'such as the name with its city.',
        );
    }
}
