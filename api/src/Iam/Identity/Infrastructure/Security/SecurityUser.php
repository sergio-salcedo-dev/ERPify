<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Security;

use DateTimeImmutable;
use Erpify\Iam\Identity\Domain\Entity\User;
use Erpify\Iam\Identity\Domain\Enum\IdentityStatus;
use Erpify\Iam\Identity\Domain\Exception\InvalidHashedPassword;
use Erpify\Iam\Identity\Domain\HashedPassword;
use Override;
use SensitiveParameter;
use Symfony\Component\Security\Core\User\EquatableInterface;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Symfony Security adapter over the framework-free {@see User} aggregate — the single place identity
 * crosses into the framework (the domain never implements a Symfony contract; deptrac forbids it).
 *
 * It carries no roles: what a person may do depends on the organization their session acts for, and is asked of
 * {@see ActiveMembership} on every request.
 */
final class SecurityUser implements UserInterface, PasswordAuthenticatedUserInterface, EquatableInterface
{
    /** Initialised, because a session written without it is read back without it, and is then equal to nothing. */
    private ?string $password = null;

    /**
     * @param HashedPassword|null $signedInWith the password a sign-in proved or has just set, when it is not the one
     *                                          that `$user` was read with
     *
     * @throws InvalidHashedPassword when none is given and the stored one cannot be read
     */
    public function __construct(
        private readonly User $user,
        #[SensitiveParameter]
        ?HashedPassword $signedInWith = null,
    ) {
        $this->password = ($signedInWith ?? $user->passwordHash())?->toString();
    }

    #[Override]
    public function getUserIdentifier(): string
    {
        return $this->user->email();
    }

    /**
     * `?string` because an `INVITED` identity has no credential yet: the base
     * {@see PasswordAuthenticatedUserInterface::getPassword()} contract is already nullable, and the
     * firewall's credentials check treats a null password as "cannot authenticate" — an `INVITED` login is
     * additionally stopped earlier by the user checker's pre-auth arm, before any password verification.
     *
     * **It is the password this sign-in rests on, and never the one stored by now.** The aggregate is the instance
     * every locked read of the same request refreshes, so asked of it, a password replaced while the sign-in was in
     * flight would become the one the token carries, and the session would match the row on every request after. Kept
     * here, the mint refuses it ({@see SessionMintingSuccessListener}).
     */
    #[Override]
    public function getPassword(): ?string
    {
        return $this->password;
    }

    /**
     * The same password under another encoding, once the store holds that one: the sign-in that proved it goes on.
     */
    public function reencodedAs(#[SensitiveParameter] string $hash): void
    {
        $this->password = $hash;
    }

    /**
     * None, ever. A role here would travel in the serialized token and outlive its withdrawal.
     *
     * @return list<string>
     */
    #[Override]
    public function getRoles(): array
    {
        return [];
    }

    /**
     * Whether the copy of this identity carried in the session still matches the one the provider just
     * reloaded — the firewall's own question, asked on every authenticated request, and this interface's only
     * consumer in the security stack ({@see \Symfony\Component\Security\Http\Firewall\ContextListener}).
     *
     * It is answered here because Symfony's default comparison knows nothing of the status.
     *
     * Each of the three facts compared answers to a caller. The CREDENTIAL, because both replacement flows
     * ({@see \Erpify\Iam\Identity\Application\CompletePasswordReset},
     * {@see \Erpify\Iam\Identity\Application\ChangeMyPassword}) swallow a failed session revoke on the stated
     * grounds that a credential change de-authenticates the old sessions natively — this comparison IS that
     * native de-authentication, so dropping it would silently degrade their containment to whatever the
     * best-effort revoke happened to achieve. The STATUS, because only an
     * `ACTIVE` identity is ever admitted and a copy that was must not outlive that, whatever changed the row. The
     * IDENTIFIER is the one the reload was resolved BY, so it cannot differ today; it is kept for a provider that
     * comes to resolve the reload by something else, such as the immutable id. Roles and suspension are not the
     * account's, and {@see ActiveMembershipListener} reads them again on every request.
     *
     * One constraint this takes on: {@see PasswordAuthenticatedUserInterface} documents a `__serialize()` that
     * stores `hash('crc32c', …)` in place of the credential, and Symfony's default comparison carries a branch
     * that tolerates the digest. This one does not. Adopting that trick here without teaching `isEqualTo` about
     * it would compare an 8-character digest against a 60-character hash on every request and eject every
     * session, including one just minted — a total, self-perpetuating outage that no test in this repository
     * would catch.
     */
    #[Override]
    public function isEqualTo(UserInterface $user): bool
    {
        if (!$user instanceof self) {
            return false;
        }

        return $this->getUserIdentifier() === $user->getUserIdentifier()
            && $this->password === $user->password
            && $this->status() === $user->status();
    }

    /**
     * The lifecycle state the admission {@see UserChecker} reads to decide whether this identity may be
     * admitted to a session (only `ACTIVE` is).
     */
    public function status(): IdentityStatus
    {
        return $this->user->status();
    }

    /**
     * Whether the wrapped identity's lockout is still in force at `$now` — the signal
     * {@see LockedIdentityLoginRefusalListener} reads beside the {@see status()} {@see UserChecker} reads,
     * orthogonal to the lifecycle state, so it can wall a locked-but-`ACTIVE` identity without the domain ever
     * implementing a Symfony contract.
     */
    public function isLockedAt(DateTimeImmutable $now): bool
    {
        return $this->user->isLockedAt($now);
    }

    /**
     * The wrapped identity's UUID, for audit actor attribution. Deliberately `?string`: this is read on
     * the audit hot path (sealed on every request), so it must degrade rather than throw — a caller with
     * no id assigned falls back to a non-user actor instead of surfacing a 500. In practice the id is
     * always present (assigned before persist), so this only ever returns null for an unsaved identity.
     */
    public function id(): ?string
    {
        return $this->user->getId();
    }

    /**
     * Whether the identity held an avatar when the provider reloaded it for this request. Not part of
     * {@see isEqualTo()}: the firewall's question is whether the session may continue, and holding a face
     * decides nothing about that.
     */
    public function hasAvatar(): bool
    {
        return null !== $this->user->getAvatarImageId();
    }
}
