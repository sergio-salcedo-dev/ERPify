<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Security;

use Override;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Decides who may read a user's avatar through the owner-scoped route: the user themself, or a caller holding
 * `users.read`. The subject is the target user's id as the route spells it.
 *
 * It is a voter of its own rather than a permission because the decision depends on the subject, which
 * {@see PermissionVoter} never reads by design, and because an owner is not a role: granting the owner branch to a
 * permission would hand every holder of it every avatar. The attribute is deliberately not shaped like
 * `<resource>.<action>`, so it is neither a published permission nor something `/me` could advertise — the owner
 * branch is a fact about one request, not about a role — and {@see PermissionVoter} abstains on it.
 *
 * The id is compared case-insensitively, since RFC 4122 hex is and the target arrives spelled by the caller; a
 * `===` would refuse a user their own face for re-casing. A caller the token does not identify as a user (an API
 * key, anonymous) never takes the owner branch.
 *
 * @extends Voter<string, string>
 */
final class UserAvatarVoter extends Voter
{
    public const string READ = 'USER_AVATAR_READ';

    public function __construct(private readonly AccessDecisionManagerInterface $accessDecisionManager)
    {
    }

    #[Override]
    protected function supports(string $attribute, mixed $subject): bool
    {
        return self::READ === $attribute && \is_string($subject);
    }

    /**
     * @SuppressWarnings("PHPMD.UnusedFormalParameter") $attribute and $vote are mandated by the Voter signature:
     * `supports()` has already narrowed the attribute to the one this voter owns, and nothing here explains a vote
     */
    #[Override]
    protected function voteOnAttribute(
        string $attribute,
        mixed $subject,
        TokenInterface $token,
        ?Vote $vote = null,
    ): bool {
        $user = $token->getUser();
        $ownId = $user instanceof SecurityUser ? $user->id() : null;

        if (null !== $ownId && 0 === \strcasecmp($ownId, (string) $subject)) {
            return true;
        }

        return $this->accessDecisionManager->decide($token, ['users.read']);
    }
}
