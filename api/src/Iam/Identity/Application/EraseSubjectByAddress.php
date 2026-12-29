<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

use Erpify\Iam\Identity\Domain\Email;
use Erpify\Iam\Identity\Domain\Exception\AdministratorErasureRequiresDemotion;
use Erpify\Iam\Identity\Domain\Repository\UserRepository;
use Erpify\Iam\Invitation\Application\PurgeUserInvitations;
use Erpify\Shared\Audit\Application\AuditLogger;
use Erpify\Shared\Audit\Domain\AuditErasureEvidence;
use Erpify\Shared\Audit\Domain\AuditLevel;
use Erpify\Shared\Persistence\Application\TransactionManager;
use SensitiveParameter;

/**
 * Erases whoever has an address, for the operator: the account when there is one, and every pending invitation to the
 * address in every organization either way.
 *
 * It is how the invitations of a person are reached when no id of theirs is: they never had an account, or an
 * administrator erased it and left the invitations of the other organizations, which were not theirs to end.
 *
 * The address is held before the account is looked for, so nobody accepts or sends an invitation to it in between. Only
 * the operator may call it: it says whether the address has an account, and it acts in every organization.
 */
final readonly class EraseSubjectByAddress
{
    public function __construct(
        private UserRepository $users,
        private IdentityAddressLock $addressLock,
        private FulfilIdentityErasure $erasure,
        private PurgeUserInvitations $invitations,
        private TransactionManager $transactions,
        private AuditLogger $auditLogger,
    ) {
    }

    /**
     * @throws AdministratorErasureRequiresDemotion when the person is an administrator of any organization
     */
    public function execute(#[SensitiveParameter] Email $address): AddressErasureResult
    {
        return $this->transactions->transactional(function () use ($address): AddressErasureResult {
            $this->addressLock->hold($address);

            $subjectId = $this->users->findByEmail($address)?->getId();

            return null === $subjectId
                ? AddressErasureResult::ofNoAccount($this->endInvitationsTo($address))
                : AddressErasureResult::ofAccount($subjectId, $this->erasure->execute($subjectId));
        });
    }

    /**
     * The evidence is a count: with no account there is no id to give a pseudonym to, and the address, or a digest of
     * it, would be the very thing erased.
     */
    private function endInvitationsTo(#[SensitiveParameter] Email $address): int
    {
        $ended = $this->invitations->purgeEveryPendingTo($address->toString());

        if ($ended > 0) {
            $this->auditLogger->log(
                AuditErasureEvidence::ACTOR_TRAIL_ERASED,
                AuditLevel::SECURITY,
                metadata: ['invitations_deleted' => $ended],
            );
        }

        return $ended;
    }
}
