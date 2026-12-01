<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application\Resource;

use SensitiveParameter;

/**
 * Wire contract of the single-identity detail view (`GET /backoffice/users/{id}`). Plain data: the
 * serialized object is this DTO, never the {@see \Erpify\Iam\Identity\Domain\Entity\User} entity — so the
 * credential, the failed-attempt counter and the lockout timestamp can never reach the wire. There is
 * deliberately NO `permissions` section: the roles ARE the authorization map, and no `User.permissions`
 * exists to serialize. `status` / `roles` carry the enum `->value`; timestamps are ATOM strings.
 *
 * `hasAvatar` says whether the user holds an avatar and nothing more: the image id is never on the wire, because the
 * shared image route serves any id to any session, so the avatar is read only through its owner-scoped route.
 *
 * It is kept SEPARATE from {@see UserListResource} even though the two shapes coincide today (see that
 * class): the detail view will diverge — hosting per-row action metadata — in a later story. Do NOT fuse.
 *
 * `secondFactorEnabled` and `secondFactorLocked` are the first such divergence: whether the identity holds an ENABLED
 * second factor (a pending enrolment gates nothing and counts as none), and whether its second step is hard-locked
 * after repeated wrong codes — so the back-office offers the administrative reset only where it applies, and asks for
 * the explicit confirmation a locked factor's reset needs. Nothing else about the factor reaches the wire: no count,
 * no date.
 */
final readonly class UserDetailResource
{
    /**
     * @param list<string> $roles
     */
    public function __construct(
        public string $id,
        #[SensitiveParameter]
        public string $email,
        public string $status,
        public array $roles,
        public string $createdAt,
        public string $updatedAt,
        public bool $hasAvatar,
        public bool $secondFactorEnabled,
        public bool $secondFactorLocked,
    ) {
    }
}
