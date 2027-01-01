<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

use Closure;
use Erpify\Iam\Identity\Domain\Entity\GeneratedRecoverySecret;
use Erpify\Iam\Identity\Domain\Entity\RecoverySecret;
use Erpify\Iam\Identity\Domain\Exception\InvalidCurrentPassword;
use Erpify\Iam\Identity\Domain\Exception\InvalidIdentityTransition;
use Erpify\Iam\Identity\Domain\Exception\InvalidSecondFactorCode;
use Erpify\Iam\Identity\Domain\Exception\RecoverySecretAlreadyExists;
use Erpify\Iam\Identity\Domain\Exception\UserNotFound;
use Erpify\Iam\Identity\Domain\HashedPassword;
use Erpify\Iam\Identity\Domain\Repository\RecoverySecretRepository;
use Erpify\Iam\Identity\Domain\Repository\UserRepository;
use Erpify\Shared\Clock\Domain\Clock;
use Erpify\Shared\Event\Domain\EventBus;
use Erpify\Shared\Persistence\Application\TransactionManager;
use SensitiveParameter;

/**
 * Issues the identity's recovery secret from its own live session, against a re-proof of the password it
 * currently holds. Any `ACTIVE` identity may mint one — there is no role gate, because the sole administrator
 * this channel exists for is not distinguishable by role from anyone else who could one day be locked out.
 *
 * The credential comparison arrives as a closure the HTTP adapter builds and is decided by
 * {@see ProveCurrentPassword}, the collaborator this shares with {@see ChangeMyPassword}: hashing and
 * verifying are algorithm knowledge belonging to Infrastructure, so the submitted password is never a value
 * this layer holds, logs or can leak into an exception context, and the policy that answers an unreadable
 * stored credential as a wrong one is stated in one place instead of two.
 *
 * The ordering is the contract:
 *   1. Wall a non-`ACTIVE` identity, in the vocabulary the rest of the product uses for it.
 *   2. Refuse a wrong current password, and a missing or refused code, BEFORE the existence of a secret is
 *      consulted and before the mint's own unit opens: the code step commits a unit of its own first
 *      ({@see ProveCurrentPassword}). The order is the security property, not a preference: answering 409 to
 *      someone who has not re-proved the credential would turn a stolen session into an oracle over whether a
 *      recovery secret exists to go looking for.
 *   3. Then lock the identity's row and ask it again, since its status or its password may have moved since the
 *      proof, and a secret minted over a password that is gone would bring back whoever it was taken from. It is
 *      the FIRST of the two locks the mint's unit takes, and that order — user, then secret — is shared with
 *      redemption, which is what makes the absence of an ABBA deadlock between the two demonstrable rather than
 *      hoped for.
 *   4. Only then read the existing row under `SELECT … FOR UPDATE` and refuse a second mint.
 *
 * The aggregate mints its own secret, so the entropy, the TTL and the plaintext assembly are all its
 * business and none of them is restated here. What comes back is the row plus the one plaintext that will
 * ever exist: never persisted, never logged, only its digest on the row. That single moment of legibility is
 * also why the audit projection can record THAT a secret was minted and nothing about WHICH — the selector is
 * the row's key, and a key that appears in the trail is a capability to close the channel in silence.
 *
 * Its object coupling sits two above the default threshold, and extracting {@see ProveCurrentPassword} did
 * not move it — measured, 15 before and 15 after, because the extraction trades one caught exception for one
 * collaborator while the closure's parameter type and the refusal it can still raise both stay in the
 * signature. That extraction was worth doing for the duplication it deleted, and it is not what this
 * suppression is about. What the number actually counts here is mostly the SIX OUTCOMES this endpoint
 * declares — its published failure vocabulary, which is the opposite of a hidden dependency — plus two
 * repository ports, an audit projection, an event bus, a transaction manager, a clock and the aggregate.
 * Every one of those is inherent to a single atomic act, and collapsing the exceptions behind a coarser one
 * would trade a readable contract for a metric.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
final readonly class MintRecoverySecret
{
    public function __construct(
        private UserRepository $users,
        private RecoverySecretRepository $secrets,
        private ProveCurrentPassword $proveCurrentPassword,
        private RecordRecoverySecretAuditBestEffort $audit,
        private EventBus $eventBus,
        private TransactionManager $transactionManager,
        private Clock $clock,
    ) {
    }

    /**
     * @param Closure(HashedPassword): bool $verifyCurrent whether the submitted current password is the
     *                                                     stored credential
     * @param string|null                   $code          the code from the identity's second factor, required
     *                                                     when it holds an enabled one
     *
     * @throws InvalidIdentityTransition   when the identity never had a credential (409)
     * @throws InvalidCurrentPassword      when the submitted current password does not match the stored one (403)
     * @throws InvalidSecondFactorCode     when the identity holds an enabled factor and the code is missing or
     *                                     refused (403)
     * @throws RecoverySecretAlreadyExists when the identity already holds one (409)
     * @throws UserNotFound                when the id resolves to no identity (404)
     */
    public function mint(
        string $userId,
        Closure $verifyCurrent,
        #[SensitiveParameter]
        ?string $code = null,
    ): GeneratedRecoverySecret {
        $now = $this->clock->now();

        // Proven before the mint's own unit: the password outside any lock, the code in a unit of its own.
        $user = $this->users->findById($userId) ?? throw UserNotFound::withId($userId);
        $user->ensureActive();

        $this->proveCurrentPassword->ensure($user, $verifyCurrent, $code);
        $proven = $user->passwordHash() ?? throw new InvalidCurrentPassword();

        $generated = $this->transactionManager->transactional(
            function () use ($userId, $now, $proven): GeneratedRecoverySecret {
                $user = $this->users->findByIdForUpdate($userId) ?? throw UserNotFound::withId($userId);
                $user->ensureActive();
                $user->ensurePasswordIsStill($proven);

                if ($this->secrets->findByUserIdForUpdate($userId) instanceof RecoverySecret) {
                    throw new RecoverySecretAlreadyExists();
                }

                $generated = RecoverySecret::mint($userId, $now);

                $this->secrets->save($generated->secret);
                $this->eventBus->publish(...$generated->secret->pullDomainEvents());

                return $generated;
            },
        );

        // Post-commit, and best-effort: the row is committed and the plaintext in hand is the only copy that
        // will ever be readable, so a failing audit write may not turn a committed mint into a 500 — the
        // owner would be left holding a secret they never saw and unable to mint another, because every
        // later attempt now meets the 409 above.
        $this->audit->recordMinted($userId);

        return $generated;
    }
}
