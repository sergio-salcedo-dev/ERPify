<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

use Erpify\Shared\Privacy\Application\ErasedPersonReferences;

/**
 * Outcome of {@see FulfilIdentityErasure}: what the chained erasure actually removed, one property per link of the
 * chain — {@see self::ERASED_CATEGORIES} is the one place that enumerates them. The two credential-recovery counts
 * are reported apart for the reason {@see IdentityErasureResult} gives: one table lapses within the hour, the
 * other holds a decade. `identityErased` is the surface-neutral fact each caller reads differently — the HTTP
 * controller turns `false` into a 404 unless an invitation went, the CLI turns it into an idempotent "nothing to erase"
 * — while the counts feed the operator's report and the compliance self-audit.
 *
 * The three anonymisation counts are separate because they are different row sets answering different
 * questions: `anonymizedAuditRows` are trail rows the subject **authored**, `anonymizedResourceRows` are
 * trail rows that **name** them, `anonymizedEventRows` are business-log rows carrying the identifier in
 * either of that table's two axes. Summing any of them would merge GDPR axes that
 * `docs/adr/regulatory-audit-trail.md` D15 keeps distinct, and would silently redefine a figure already
 * published in `GDPR_ERASURE_EXECUTED` and printed by the CLI.
 *
 * `anonymizedEventRows` is the one disjunct of {@see erasedAnything()} that cannot decide the answer on its
 * own: the business-log pass runs only for a subject whose identity was live, so a positive count there
 * implies `identityErased`. It is kept in the disjunction rather than dropped because the method states a
 * property of the whole result — "this erasure removed something" — and a term that is currently implied is
 * cheaper to leave than to rediscover the day that pass gains a second trigger.
 *
 * @SuppressWarnings("PHPMD.ExcessiveParameterList") one count per link of the chain, as
 *                                                   {@see self::ERASED_CATEGORIES} enumerates them: grouping them
 *                                                   would hide that list
 */
final readonly class FulfilIdentityErasureResult
{
    /**
     * What the operator is consenting to, one entry per promoted constructor property, in constructor
     * order — which is NOT the order the chain runs in (the invitation purge leads, and that position is
     * load-bearing; {@see FulfilIdentityErasure} argues why). The map lives
     * beside the properties because an enumeration kept anywhere else drifts from them silently: the
     * recovery-secret link was added to this DTO and to the CLI's success line while three prose
     * descriptions of the same chain kept naming eight links, so the confirmation prompt asked consent for
     * less than the erasure destroys. A surface that asks or explains renders this map rather than writing
     * its own sentence, and {@see FulfilIdentityErasureResultTest} holds the two sets equal in both
     * directions, so a tenth property cannot arrive without its label.
     *
     * This map is the only enumeration of WHAT the chain erases: every console surface that lists the links —
     * the consent prompt, the help, the "nothing to erase" notice and the success report — renders it, and the
     * docblocks that describe the chain point here instead of listing it. The ORDER the chain runs in is not
     * here and is argued in {@see FulfilIdentityErasure}'s docblock, which walks the links for that reason.
     * What the map cannot vouch for is whether a label describes its property correctly; that stays a review
     * matter.
     *
     * @var array<string, string>
     */
    public const array ERASED_CATEGORIES = [
        'identityErased' => 'the identity itself, its email and its credential hash',
        'resetTokensDeleted' => 'every pending password-reset token',
        'recoverySecretsDeleted' => 'its administrative recovery secret',
        'anonymizedAuditRows' => 'the audit rows it authored',
        'anonymizedResourceRows' => 'the audit rows that name it',
        'anonymizedEventRows' => 'its identifier inside the business event log',
        'sessionsDeleted' => 'its sessions',
        'membershipsDeleted' => 'its organization membership',
        'invitationsDeleted' => 'the invitations it accepted, and the pending ones to its address',
        'contextReferences' => 'the references to it held by other modules',
        'totpFactorsDeleted' => 'its two-step verification factor and the key that sealed its secret',
        'avatarReleaseQueued' => 'the request to destroy its avatar image, carried out once the queue drains',
        'owedAdministratorAlertsDeleted' => 'the alerts still owed to the other administrators about it',
    ];

    public function __construct(
        public bool $identityErased,
        public int $resetTokensDeleted,
        public int $recoverySecretsDeleted,
        public int $anonymizedAuditRows,
        public int $anonymizedResourceRows,
        public int $anonymizedEventRows,
        public int $sessionsDeleted,
        public int $membershipsDeleted,
        public int $invitationsDeleted,
        public ErasedPersonReferences $contextReferences,
        public int $totpFactorsDeleted = 0,
        public int $avatarReleaseQueued = 0,
        public int $owedAdministratorAlertsDeleted = 0,
    ) {
    }

    public function erasedAnything(): bool
    {
        return $this->identityErased || $this->rowsTouched() > 0;
    }

    /**
     * Every count in one sum, which is the same question as the disjunction of "is any of them positive" because
     * a count is never negative — and keeps the method from growing a branch each time the chain gains a link.
     */
    private function rowsTouched(): int
    {
        return $this->resetTokensDeleted
            + $this->recoverySecretsDeleted
            + $this->anonymizedAuditRows
            + $this->anonymizedResourceRows
            + $this->anonymizedEventRows
            + $this->sessionsDeleted
            + $this->membershipsDeleted
            + $this->invitationsDeleted
            + $this->contextReferences->total()
            + $this->totpFactorsDeleted
            + $this->avatarReleaseQueued
            + $this->owedAdministratorAlertsDeleted;
    }
}
