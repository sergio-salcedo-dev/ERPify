<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

/**
 * Records a refused password of an account that somebody tried to join an organization with, holding an invitation to
 * its address and signed in to nothing.
 *
 * **The organization that invited never finds the row.** Whether the address has an account is not its to know, and a
 * row saying that a password was wrong would tell it. The row is about the account and goes where every row about the
 * person goes ({@see RecordIdentityAudit}). It does not carry the invitation, which would tell the organization of the
 * account that another one had invited its member. When the address has no account there is nobody to name: the row is
 * in nobody's trail and carries the invitation, which only the operator can tie to who sent it.
 *
 * It holds the person's row while it writes, for the reason {@see IdentityRowLock} gives, so call it with no
 * transaction open. A failed write is not swallowed: a refusal nobody could record is answered as a fault.
 */
final readonly class RecordRefusedAccountProof
{
    private const string REFUSED_ACTION = 'INVALID_CURRENT_PASSWORD';

    public function __construct(
        private IdentityRowLock $identityRows,
        private RecordIdentityAudit $audit,
    ) {
    }

    /**
     * @param string|null $accountId the account whose password it was not, or `null` when the address has none
     */
    public function record(?string $accountId, string $invitationId): void
    {
        $named = null !== $accountId && $this->identityRows->whileHeld(
            $accountId,
            fn () => $this->audit->record(self::REFUSED_ACTION, $accountId),
        );

        if (!$named) {
            $this->audit->recordOfNobody(self::REFUSED_ACTION, ['invitation_id' => $invitationId]);
        }
    }
}
