<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

use Erpify\Iam\Identity\Domain\Entity\RecoverySecret;
use Erpify\Iam\Identity\Domain\Enum\SecondFactorState;
use Erpify\Iam\Identity\Domain\Exception\InvalidIdentityTransition;
use Erpify\Iam\Identity\Domain\Exception\UserNotFound;
use Erpify\Iam\Identity\Domain\HashedPassword;
use Erpify\Iam\Identity\Domain\Repository\PasswordResetTokenRepository;
use Erpify\Iam\Identity\Domain\Repository\RecoverySecretRepository;
use Erpify\Iam\Identity\Domain\Repository\TotpFactorRepository;
use Erpify\Iam\Identity\Domain\Repository\UserRepository;
use Erpify\Iam\Session\Application\RevokeAllSessions;
use Erpify\Organization\Membership\Application\FindMembershipStanding;
use Erpify\Shared\Event\Domain\EventBus;
use Erpify\Shared\Persistence\Application\TransactionManager;
use Erpify\Shared\Tenancy\Application\OrganizationScope;
use Erpify\Shared\Uuid\Domain\InvalidUuidException;
use Erpify\Shared\Uuid\Domain\Uuid;

/**
 * Takes an account out of the hands of whoever holds its password, in every organization at once: its password becomes
 * one nobody knows, the reset links already sent and the recovery secret go, and every session ends. The owner comes
 * back through the forgotten-password flow. Who belongs to what, and with which roles, does not change.
 *
 * **The second factor stays.** The forgotten-password flow asks for its code, so it is what stands between the account
 * and somebody who reads the owner's mail. Its state is answered, because a factor the intruder enrolled keeps the
 * owner out and {@see ResetSecondFactor} is what removes it.
 *
 * **One transaction, in the order every path over these rows takes**: the identity, then the recovery secret, then the
 * sessions ({@see RevokeAllSessions} nests in it). A reset being completed, a secret being redeemed or minted and a
 * change of password all hold the identity first: one that commits before this is undone by it, and one that waited
 * for it finds its token, its secret or the password it proved gone. Whatever ends signed in after that is refused its
 * session, because the mint holds the identity too and compares the password it was signed in with
 * ({@see \Erpify\Iam\Session\Application\SessionSubjectLock::holdForSignIn()}).
 *
 * Run again it does the same again, and a password set in between stops working too.
 *
 * It asks for no proof and no organization: its one driver is the operator of the host. Each organization of the person
 * gets the row in its own trail, and nobody's has it when they belong to none.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the stores of every way into an account, and one act over them
 */
final readonly class SecureAccount
{
    private const string SECURED_ACTION = 'ACCOUNT_SECURED';

    public function __construct(
        private UserRepository $users,
        private PasswordResetTokenRepository $resetTokens,
        private RecoverySecretRepository $recoverySecrets,
        private TotpFactorRepository $factors,
        private RevokeAllSessions $revokeAllSessions,
        private FindMembershipStanding $memberships,
        private OrganizationScope $scope,
        private RecordIdentityAudit $audit,
        private EventBus $eventBus,
        private TransactionManager $transactionManager,
    ) {
    }

    /**
     * @param HashedPassword $unknownToAnybody the hash of a value thrown away as soon as it was hashed
     *
     * @throws InvalidUuidException      when the id is not a well-formed UUID
     * @throws UserNotFound              when it names no account
     * @throws InvalidIdentityTransition when the account never had a password, so there is nothing to take back
     *
     * @return SecondFactorState what the account still asks for besides the password its owner will set
     */
    public function run(string $userId, HashedPassword $unknownToAnybody): SecondFactorState
    {
        Uuid::ensure($userId);

        return $this->transactionManager->transactional(
            function () use ($userId, $unknownToAnybody): SecondFactorState {
                $user = $this->users->findByIdForUpdate($userId) ?? throw UserNotFound::withId($userId);

                $user->invalidatePassword($unknownToAnybody);
                $this->users->save($user);
                $this->eventBus->publish(...$user->pullDomainEvents());

                $this->resetTokens->deleteAllForUser($userId);
                $this->withdrawRecoverySecret($userId);
                $this->revokeAllSessions->revoke($userId);

                $record = fn () => $this->audit->record(self::SECURED_ACTION, $userId);
                $organizations = \array_keys($this->memberships->allOf($userId));

                foreach ($organizations as $organizationId) {
                    $this->scope->within($organizationId, $record);
                }

                if ([] === $organizations) {
                    $record();
                }

                return $this->factors->stateOf($userId);
            },
        );
    }

    private function withdrawRecoverySecret(string $userId): void
    {
        $secret = $this->recoverySecrets->findByUserIdForUpdate($userId);

        if (!$secret instanceof RecoverySecret) {
            return;
        }

        $secret->revoke();
        $this->eventBus->publish(...$secret->pullDomainEvents());
        $this->recoverySecrets->remove($secret);
    }
}
