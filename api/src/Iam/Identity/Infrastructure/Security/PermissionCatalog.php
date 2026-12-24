<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Security;

use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * Every permission the installation publishes — the enumerable counterpart to {@see AuthorizationPolicy},
 * which answers "may these roles do X?" for one permission at a time and deliberately cannot enumerate.
 * Anything that needs the *set* rather than a verdict (the `/me` authorization read-model) walks this list
 * and filters it through the policy; see {@see PermissionResolver}.
 *
 * Central, and holding other modules' strings, on purpose. A per-module provider would have to implement an
 * interface declared here and hand back {@see Permission} objects — types, therefore a compile-time import
 * from `Backoffice/*` into `Iam`, which the bounded-context gates reject and which no allowlist entry would
 * legitimately cover. Strings are not dependencies: this is the shape {@see StaticAuthorizationPolicy} already
 * has, listing `auditTrail.read` and `bankAccount.changeStatus` without depending on either module. The
 * catalog belongs to the authorization plane and moves with it if that plane is extracted to a shared kernel.
 *
 * Data, never mechanism — pinned by a tokenising tripwire, exactly like the policy's own maps. The price of
 * centralising is that a new resource now costs one line here where it used to cost nothing; the completeness
 * gate ({@see \Erpify\Tests\Unit\Iam\Identity\Infrastructure\Security\PermissionCatalogCoversEveryGatedRouteTest})
 * is what makes that price safe, by turning a forgotten entry into a failed build rather than a client-side
 * gate that silently denies.
 */
#[AsAlias(PublishedPermissions::class)]
final readonly class PermissionCatalog implements PublishedPermissions
{
    /**
     * Every published permission. The completeness gate
     * ({@see \Erpify\Tests\Unit\Iam\Identity\Infrastructure\Security\PermissionCatalogCoversEveryGatedRouteTest})
     * asserts the catalog is a *superset* of what the tree gates — both the `#[IsGranted]` attributes and the
     * permissions checked imperatively against the authorization checker — never an equality, so a permission
     * may be declared here ahead of the endpoint that reaches it without breaking the gate.
     *
     * That slack is load-bearing for `users.grantAdmin`, which gates a *payload* rather than a route: both
     * endpoints that can hand out `ADMIN` are already `#[IsGranted]` on their own action, and the extra
     * permission is checked imperatively inside them, only when the submitted role set carries `ADMIN`. The
     * gate discovers routes by reading `#[IsGranted]` arguments, so it is blind to that check — what pins the
     * spelling instead is a refusal test per endpoint, each driving it with this permission withheld.
     *
     * @var list<string>
     */
    private const array PERMISSIONS = [
        'auditTrail.read',
        'bank.read',
        'bank.write',
        'bank.delete',
        'bankAccount.read',
        'bankAccount.write',
        'bankAccount.delete',
        'bankAccount.changeStatus',
        'bankAccount.attachEvidence',
        'bankAccount.readEvidence',
        'document.write',
        'document.rescan',
        'document.erase',
        'document.download',
        'document.custody',
        'document.version',
        'organization.read',
        'users.read',
        'users.invite',
        'users.revokeInvitation',
        'users.resendInvitation',
        'users.changeStatus',
        'users.changeRoles',
        'users.grantAdmin',
        'users.erase',
        'users.unlock',
        'users.resetSecondFactor',
    ];

    /**
     * @throws InvalidPermission if a catalog entry is not a well-formed `<resource>.<action>`; a typo here is
     *                           a bug, kept out by the catalog's own well-formedness test
     *
     * @return list<Permission>
     */
    public function all(): array
    {
        return \array_map(Permission::fromString(...), self::PERMISSIONS);
    }

    /**
     * Whether $candidate is a permission this installation publishes. Takes a raw string because its callers
     * hold one: the voter is handed whatever attribute a check names, and the completeness gate reads
     * unvalidated arguments straight from attributes and from source.
     */
    #[Override]
    public function contains(string $candidate): bool
    {
        return \in_array($candidate, self::PERMISSIONS, true);
    }
}
