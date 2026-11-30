<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Security;

use Erpify\Shared\ErrorContract\Domain\Exception\RateLimitExceeded;

/**
 * The per-identity budget a session-authenticated route spends at its controller edge, before any use case runs,
 * on an act proven by the identity's second factor — confirming an enrolment with a code, disabling the factor with
 * one. Each such route has a bucket of its own, so a session draining one cannot refuse the owner's sign-in or the
 * owner's other second-factor acts with a 429.
 *
 * It is the contract the `code-proof` class of `api/.credential-proof-policy` recognises: a route in that class must
 * spend a budget of this type and only then reach a use case that verifies the proof. Recognised by type rather than
 * by class, so the budget of a route proven by a WebAuthn assertion joins the class by implementing it. Every
 * implementation is an attenuator, never the wall: the wall is counted on the factor row.
 */
interface SecondFactorProofBudget
{
    /**
     * @throws RateLimitExceeded when this identity has spent the route's budget for the current window (429)
     */
    public function ensureWithinBudget(string $identityId): void;
}
