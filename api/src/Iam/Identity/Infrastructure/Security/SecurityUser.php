<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Security;

use DateTimeImmutable;
use Erpify\Iam\Identity\Domain\Entity\User;
use Erpify\Iam\Identity\Domain\Enum\IdentityStatus;
use Erpify\Iam\Identity\Domain\Exception\InvalidHashedPassword;
use Override;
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
final readonly class SecurityUser implements UserInterface, PasswordAuthenticatedUserInterface, EquatableInterface
{
    public function __construct(private User $user)
    {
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
     */
    #[Override]
    public function getPassword(): ?string
    {
        return $this->user->passwordHash()?->toString();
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
     * It is answered here because Symfony's default comparison reads the credential straight off the
     * deserialised copy, and that copy reaches the comparison through no provider: a stored hash
     * {@see \Erpify\Iam\Identity\Domain\HashedPassword} refuses would escape from inside the firewall, where it
     * carries no marker and lands as a 500 on every request the cookie is sent with. An unreadable credential
     * is therefore equal to nothing — this copy included — so the token is dropped and the caller is sent back
     * to the door, the same fail-closed {@see UserProvider} applies to the row it loads.
     *
     * Each of the three facts compared answers to a caller. The CREDENTIAL, because both replacement flows
     * ({@see \Erpify\Iam\Identity\Application\CompletePasswordReset},
     * {@see \Erpify\Iam\Identity\Application\ChangeMyPassword}) swallow a failed session revoke on the stated
     * grounds that a credential change de-authenticates the old sessions natively — this comparison IS that
     * native de-authentication, so dropping it would silently degrade their containment to whatever the
     * best-effort revoke happened to achieve. The STATUS, for the same reason on behalf of
     * {@see \Erpify\Iam\Identity\Application\ChangeUserStatus}: a deactivation touches no credential, so without this
     * clause its best-effort revoke would be the only thing standing between a retired identity and its live
     * sessions, and a revoke failing after the commit would leave it signed in until the session's TTL. The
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

        try {
            $credential = $this->getPassword();
            $theirs = $user->getPassword();
        } catch (InvalidHashedPassword) {
            return false;
        }

        return $this->getUserIdentifier() === $user->getUserIdentifier()
            && $credential === $theirs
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
