<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Security;

use Override;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Votes on `<resource>.<action>` authorization attributes by delegating to the {@see AuthorizationPolicy}.
 * The first custom voter in the app.
 *
 * It supports ONLY the permissions the installation publishes ({@see PublishedPermissions}), so it abstains on
 * Symfony's own vocabulary (`ROLE_*`, `IS_AUTHENTICATED_*`, `PUBLIC_ACCESS`) and on any other attribute, dotted
 * or not: those flow to whichever voter owns them, and this voter never contends over one. Supporting by shape
 * alone would claim every `<x>.<y>`, and the tier policy grants an unknown resource's tier verbs (and `ADMIN`
 * everything), so under the `affirmative` strategy its GRANT would overrule another voter's DENY on an
 * attribute that is not a permission at all — a `featureFlag.read`, say. Claiming only published permissions
 * keeps an unknown attribute fail-closed: every voter abstains and the decision manager denies. The roles are
 * those of the person's membership in the organization their session acts for ({@see ActiveMembership}), never the
 * token's, and with nothing bound to the request nothing is permitted. The `$subject` is accepted but never read:
 * authorization here is resource-and-action, not row-level (reading it would make this attribute-based access control —
 * a different model behind a different decision record).
 *
 * @extends Voter<string, mixed>
 */
final class PermissionVoter extends Voter
{
    public function __construct(
        private readonly AuthorizationPolicy $policy,
        private readonly PublishedPermissions $permissions,
        private readonly ActiveMembership $membership,
    ) {
    }

    /**
     * @SuppressWarnings("PHPMD.UnusedFormalParameter") $subject is mandated by the Voter signature and is
     * deliberately not read — support is decided by the attribute alone
     */
    #[Override]
    protected function supports(string $attribute, mixed $subject): bool
    {
        return $this->permissions->contains($attribute);
    }

    /**
     * @SuppressWarnings("PHPMD.UnusedFormalParameter") $subject and $vote are mandated by the Voter
     * signature; $subject is deliberately not read (see class docblock) and $vote is unused here
     */
    #[Override]
    protected function voteOnAttribute(
        string $attribute,
        mixed $subject,
        TokenInterface $token,
        ?Vote $vote = null,
    ): bool {
        $user = $token->getUser();

        return $this->policy->permits(
            Permission::fromString($attribute),
            $this->membership->rolesOf($user instanceof SecurityUser ? $user->id() : null),
        );
    }
}
