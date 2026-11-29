<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

use Closure;
use Erpify\Iam\Identity\Domain\Entity\User;
use Erpify\Iam\Identity\Domain\Exception\InvalidCurrentPassword;
use Erpify\Iam\Identity\Domain\Exception\InvalidHashedPassword;
use Erpify\Iam\Identity\Domain\Exception\InvalidSecondFactorCode;
use Erpify\Iam\Identity\Domain\Exception\SecondFactorIntegrityFailure;
use Erpify\Iam\Identity\Domain\HashedPassword;
use Erpify\Shared\ErrorContract\Domain\Exception\RateLimitExceeded;
use LogicException;
use SensitiveParameter;

/**
 * The one place an identity re-proves the credentials it already holds: replacing the password
 * ({@see ChangeMyPassword}), minting or revoking a recovery secret ({@see MintRecoverySecret},
 * {@see RevokeRecoverySecret}), enrolling a second factor ({@see EnrolTotpFactor}), and, through
 * {@see ProveActorPassword}, every act of administrative authority that re-proves the caller. The membership is the
 * invariant — every act that creates, replaces or destroys a credential, or decides who holds authority, re-proves
 * it, and destroying a capability is as sensitive as granting one. The membership is held by
 * `api/.credential-proof-policy` (`make php.lint.credential-proof`).
 *
 * **The second factor is part of the proof (owner's decision of 2026-11-29).** When the identity holds an enabled
 * factor, a correct password is not enough: the code from that factor is required in the same request and checked
 * AFTER the password, so only a holder of the password can spend the factor's budget or its count. A missing code and
 * a refused one are the same answer, {@see InvalidSecondFactorCode}, and a refusal's count commits before it
 * propagates. Deciding it here rather than in each use case is what makes a route that re-proves a password and
 * forgets the code impossible to write: the code argument defaults to none, which an enabled factor refuses.
 *
 * **What is shared is a security policy, not four lines of convenience.** A stored credential that cannot be
 * read — absent, or corrupt enough that {@see User::passwordHash()} refuses it — is answered as a WRONG one
 * rather than as a 500. That is deliberate and it is the property worth stating once: the two states are
 * indistinguishable to whoever is typing, so a divergent answer would tell a caller which identities have an
 * unusable credential row. Reporting the corruption is the integrity probe's job, not this endpoint's. Two
 * copies of that reasoning are two places it can quietly stop agreeing.
 *
 * The comparison arrives as a closure the HTTP adapter builds, and it stays that way here: hashing and
 * verifying are algorithm knowledge belonging to Infrastructure, so neither this class nor anything it calls
 * ever holds the submitted plaintext. What crosses the boundary is a boolean.
 *
 * It is an Application collaborator rather than a method on {@see User} deliberately. Pushing it into the
 * aggregate would look like Tell-Don't-Ask, but the verification mechanism is supplied from Infrastructure as
 * a callback — so the aggregate would have to learn about the callback protocol purely to repair a use-case
 * interaction, which trades a small ask for a real dependency in the wrong direction.
 *
 * It takes the aggregate by parameter and holds no state. **The caller must hold the identity's row**, inside its
 * own unit of work, before calling: the code step takes the factor's row next, in the erasure's lock order, and
 * commits its count with the caller's unit.
 */
final readonly class ProveCurrentPassword
{
    public function __construct(private VerifySecondStep $verifySecondStep)
    {
    }

    /**
     * @param Closure(HashedPassword): bool $verify whether the submitted current password is the stored one
     * @param string|null                   $code   the code from the identity's second factor, when it holds one
     *
     * @throws InvalidCurrentPassword       when the password is not the stored one, when there is no credential, or
     *                                      when the stored one is unreadable — one answer for all three
     * @throws InvalidSecondFactorCode      when the identity holds an enabled factor and the code is missing or
     *                                      refused (403); a refusal's count commits
     * @throws RateLimitExceeded            when a code is evaluated past the identity's code budget (429)
     * @throws SecondFactorIntegrityFailure when the factor's sealed secret cannot be opened (500)
     */
    public function ensure(User $user, Closure $verify, #[SensitiveParameter] ?string $code = null): SecondStep
    {
        // The `??` alone never fires on a corrupt row: `passwordHash()` raises before it can, and the
        // marker-less exception would land as a 500 where this plainly intends a refusal.
        try {
            $current = $user->passwordHash() ?? throw new InvalidCurrentPassword();
        } catch (InvalidHashedPassword) {
            throw new InvalidCurrentPassword();
        }

        if (!$verify($current)) {
            throw new InvalidCurrentPassword();
        }

        $userId = $user->getId() ?? throw new LogicException('A persisted identity must have an id.');

        return match ($this->verifySecondStep->verifyHeld($userId, $code)) {
            SecondStepVerdict::NotRequired => SecondStep::notRequired($userId),
            SecondStepVerdict::Accepted => SecondStep::accepted($userId),
            SecondStepVerdict::Missing, SecondStepVerdict::Refused => throw new InvalidSecondFactorCode(),
        };
    }
}
