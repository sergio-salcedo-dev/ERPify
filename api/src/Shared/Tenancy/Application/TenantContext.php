<?php

declare(strict_types=1);

namespace Erpify\Shared\Tenancy\Application;

/**
 * The organization the unit of work in flight acts for: the request of a signed-in member, a console command
 * given one, or the delivery of a message published under one.
 *
 * The answer is always the server's own — the admitted session row, an operator's option on the host, a stamp
 * this application put on the message — and never a value a client sent. An organization id names a company,
 * not a person.
 */
interface TenantContext
{
    /**
     * A UUID, never empty and never `null`: work that acts for no organization (an anonymous request, a
     * scheduler tick, a platform command) has no answer here, and asking is the defect.
     *
     * @throws TenantNotInContext when the unit of work acts for no organization
     */
    public function organizationId(): string;
}
