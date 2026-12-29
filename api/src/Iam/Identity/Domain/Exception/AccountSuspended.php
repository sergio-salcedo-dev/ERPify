<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Domain\Exception;

use Erpify\Shared\ErrorContract\Domain\Exception\DomainException;
use Erpify\Shared\ErrorContract\Domain\Exception\Forbidden;

/**
 * The answer to somebody who signs in to an organization that suspended them: a SPECIFIC 403 that carries a real next
 * step (contact an administrator to restore access). Only who has already proven the account is theirs meets it, with
 * their password and their code or with a recovery secret, because it is raised where the session would be minted.
 *
 * Overrides `type()` to the specific `account-suspended` while the {@see Forbidden} marker keeps the 403
 * status — the same marker-plus-`type()` pattern the `InvalidSearchCriteria` family uses. Carries no
 * `AccessDeniedException` in its chain, so `UnauthenticatedAccessListener` leaves it alone and the RFC 9457
 * pipeline emits the 403 through the marker branch.
 */
final class AccountSuspended extends DomainException implements Forbidden
{
    public function __construct()
    {
        parent::__construct(
            type: 'account-suspended',
            title: 'Your account has been suspended. Contact an administrator to restore access.',
        );
    }
}
