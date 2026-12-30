<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

use Erpify\Iam\Identity\Domain\Email;
use Erpify\Iam\Identity\Domain\Entity\User;
use Erpify\Iam\Identity\Domain\Exception\AdministrationNoLongerHeld;
use Erpify\Iam\Identity\Domain\Exception\AdministratorRemovalRequiresDemotion;
use Erpify\Iam\Identity\Domain\Exception\RemovalTimedOut;
use Erpify\Iam\Identity\Domain\Exception\SelfRemovalForbidden;
use Erpify\Iam\Identity\Domain\Exception\UserNotFound;
use Erpify\Iam\Identity\Domain\Repository\UserRepository;
use Erpify\Organization\Membership\Application\ChangeMembership;
use Erpify\Organization\Membership\Application\OrganizationMembers;
use Erpify\Shared\Audit\Application\ActorContextFactory;
use Erpify\Shared\Persistence\Application\TimeBoundTransaction;
use Erpify\Shared\Persistence\Application\TimeRanOut;
use Erpify\Shared\Persistence\Application\TransactionManager;
use Erpify\Shared\Uuid\Domain\InvalidUuidException;
use Erpify\Shared\Uuid\Domain\Uuid;

/**
 * Removes a person from the organization in context. Its own rows stop naming them ({@see LeaveOrganization}), and when
 * no other organization has them their account is erased as well ({@see FulfilIdentityErasure}), because an account
 * nobody admits would keep a person's data with no reason left to.
 *
 * **One transaction holds all of it**, whichever of the two it turns out to be. A failure half way leaves the person a
 * member as they were, so there is no removal to resume and no account forgotten between two steps.
 *
 * **Which of the two it was is the operator's to know**, since it says whether the person works elsewhere: the route
 * drops what {@see run()} returns.
 *
 * The locks are taken in the order of everybody else: the person's address, the organization, their identity, their
 * membership, and then the rows the passes rewrite. Whoever invites them, accepts or erases them holds the address
 * first, so the invitations that name them need no place of their own in that order. It is read without a lock, since
 * nothing changes it. **A request about somebody who is not of the organization is answered before any of them but the
 * organization's**: otherwise it would hold, and wait for, a person of another one.
 *
 * Everything the request was admitted on is asked again under them: that the caller still administers, that the person
 * is still here, what they are here, and whether they are anywhere else. Whoever grants a membership holds
 * the identity too, so that last answer lasts until the commit.
 *
 * An administrator of this organization is not removed: another takes the role from them first, which leaves in the
 * trail who did it, and is refused for the last one. That they administer another organization is no obstacle here and
 * is not said.
 *
 * The operator's command acts as `system`. It may run for a person who is not of the organization any more, to finish
 * what left rows behind, but only while another organization has them: with none, erasing the account is another act.
 * Where there is nothing of them to end or to rewrite it refuses, since there was no removal to record.
 * It has no time limit, so it is also the way out for a person with more rows than the limit allows.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the refusals one act declares and the locks it takes
 * @SuppressWarnings("PHPMD.ExcessiveParameterList") a collaborator for each lock and question the order above names
 */
final readonly class RemoveFromOrganization
{
    public function __construct(
        private AdministrationLock $administrationLock,
        private IdentityAddressLock $addressLock,
        private UserRepository $users,
        private AccountActPolicy $accountActs,
        private OrganizationPeople $people,
        private OrganizationMembers $members,
        private ChangeMembership $changeMembership,
        private LeaveOrganization $leaveOrganization,
        private FulfilIdentityErasure $fulfilIdentityErasure,
        private TimeBoundTransaction $timeBoundTransaction,
        private TransactionManager $transactionManager,
        private ActorContextFactory $actorContext,
    ) {
    }

    /**
     * @throws InvalidUuidException                 when the id is not one (400)
     * @throws SelfRemovalForbidden                 when the acting administrator targets themselves (409)
     * @throws AdministrationNoLongerHeld           when the acting person no longer administers the organization (403)
     * @throws UserNotFound                         when the person is nobody of the organization (404)
     * @throws AdministratorRemovalRequiresDemotion when the person administers the organization (409)
     * @throws RemovalTimedOut                      when it could not finish in time; nothing was changed (503)
     */
    public function run(string $userId): RemovalEnd
    {
        Uuid::ensure($userId);

        if ($this->actorContext->current()->isUser($userId)) {
            throw SelfRemovalForbidden::forActor($userId);
        }

        $remove = fn (): RemovalEnd => $this->remove($userId);

        if ($this->accountActs->isTheOperator()) {
            return $this->transactionManager->transactional($remove);
        }

        try {
            return $this->timeBoundTransaction->run(IrreversibleActLimits::ofARequest(), $remove);
        } catch (TimeRanOut $timeRanOut) {
            throw new RemovalTimedOut($timeRanOut);
        }
    }

    private function remove(string $userId): RemovalEnd
    {
        if (!$this->accountActs->isTheOperator()) {
            $this->ensureNobodyElsesIsHeld($userId);
        }

        $address = $this->users->findById($userId)?->email();
        $address = null === $address ? null : Email::stored($address);

        if ($address instanceof Email) {
            $this->addressLock->hold($address);
        }

        // Asked of whoever acts before the person is, so somebody who no longer administers learns nothing of an id.
        $this->administrationLock->take();

        if (!$address instanceof Email || !$this->users->findByIdForUpdate($userId) instanceof User) {
            throw UserNotFound::withId($userId);
        }

        $this->accountActs->ensureIncluded($userId);

        if (true === $this->changeMembership->standingForUpdate($userId)?->holdsAdministration()) {
            throw AdministratorRemovalRequiresDemotion::forUser($userId);
        }

        if ($this->members->belongsElsewhere($userId)) {
            $this->leaveOrganization->leave($userId, $address);

            return RemovalEnd::ACCOUNT_KEPT;
        }

        $this->people->ensureIncludes($userId);
        $this->fulfilIdentityErasure->execute($userId);

        return RemovalEnd::ACCOUNT_ERASED;
    }

    /**
     * Somebody who no longer administers is told so, and not whether the id is of somebody here.
     *
     * @throws AdministrationNoLongerHeld
     * @throws UserNotFound
     */
    private function ensureNobodyElsesIsHeld(string $userId): void
    {
        try {
            $this->people->ensureIncludes($userId);
        } catch (UserNotFound $userNotFound) {
            $this->administrationLock->take();

            throw $userNotFound;
        }
    }
}
