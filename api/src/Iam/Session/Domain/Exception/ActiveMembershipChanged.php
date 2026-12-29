<?php

declare(strict_types=1);

namespace Erpify\Iam\Session\Domain\Exception;

use Erpify\Shared\ErrorContract\Domain\Exception\Conflict;
use Erpify\Shared\ErrorContract\Domain\Exception\DomainException;
use Erpify\Shared\Monitoring\Domain\RoutineOutcome;

/**
 * A page asks for something while the browser's session is no longer the one it was drawn for: another tab changed the
 * organization, or signed in again. Nothing was done, so reloading the page and asking again is always safe.
 */
final class ActiveMembershipChanged extends DomainException implements Conflict, RoutineOutcome
{
    public function __construct()
    {
        parent::__construct(
            type: 'active-membership-changed',
            title: 'This page belongs to an earlier session. Reload it and try again.',
        );
    }
}
