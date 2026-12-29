<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Domain\Exception;

use Erpify\Shared\ErrorContract\Domain\Exception\DomainException;
use Erpify\Shared\ErrorContract\Domain\Exception\Forbidden;

/**
 * Raised when whoever asks to change what somebody may do in the organization is no longer one of its administrators at
 * the moment the change is decided. The request was admitted while they still were; another administrator took the role
 * away, or stopped them, in between.
 *
 * A `Forbidden` (403), as the same request sent a moment later would be answered.
 */
final class AdministrationNoLongerHeld extends DomainException implements Forbidden
{
    public function __construct()
    {
        parent::__construct(
            type: 'administration-no-longer-held',
            title: 'You no longer administer this organization.',
        );
    }
}
