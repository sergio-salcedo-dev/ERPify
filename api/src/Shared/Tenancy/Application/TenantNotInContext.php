<?php

declare(strict_types=1);

namespace Erpify\Shared\Tenancy\Application;

use LogicException;

/**
 * Something that belongs to one organization was reached by work that acts for none.
 *
 * A server fault, so it answers 500 rather than a status a client could correct: the entry point either should
 * have opened a tenant or should not have reached this code. Refusing is the point, because the alternative
 * to an answer is a read that spans every organization.
 */
final class TenantNotInContext extends LogicException
{
    public function __construct()
    {
        parent::__construct('No organization is in context for the unit of work in flight.');
    }
}
