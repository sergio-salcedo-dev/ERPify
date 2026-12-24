<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Infrastructure\Security;

use Erpify\Iam\Identity\Infrastructure\Security\Permission;
use Erpify\Iam\Identity\Infrastructure\Security\PermissionCatalog;
use Erpify\Iam\Identity\Infrastructure\Security\StaticAuthorizationPolicy;
use Erpify\Shared\Access\Domain\Role;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * `organization.read` is reached by the read tier and by nothing else: the resource tiers and declares no
 * row, so every role on the privilege ladder reads the organization it belongs to while a role outside the
 * ladder — the audit reader, or no role at all — does not.
 *
 * @internal
 */
#[CoversClass(StaticAuthorizationPolicy::class)]
#[CoversClass(PermissionCatalog::class)]
final class StaticAuthorizationPolicyOrganizationResourceTest extends TestCase
{
    private const string READ = 'organization.read';

    public function testThePermissionIsPublished(): void
    {
        $this->assertTrue((new PermissionCatalog())->contains(self::READ));
    }

    #[DataProvider('provideEveryTierReadsTheOrganizationCases')]
    public function testEveryTierReadsTheOrganization(string $role): void
    {
        $this->assertTrue((new StaticAuthorizationPolicy())->permits(Permission::fromString(self::READ), [$role]));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideEveryTierReadsTheOrganizationCases(): iterable
    {
        foreach ([Role::VIEWER, Role::EDITOR, Role::MANAGER, Role::ADMIN] as $role) {
            yield $role->value => [$role->value];
        }
    }

    public function testARoleOutsideTheLadderIsDenied(): void
    {
        $policy = new StaticAuthorizationPolicy();

        $this->assertFalse($policy->permits(Permission::fromString(self::READ), [Role::AUDIT_READER->value]));
        $this->assertFalse($policy->permits(Permission::fromString(self::READ), []));
    }

    /**
     * No declared row stands behind the grant: with the tiers emptied nobody reads it, the administrator
     * included.
     */
    public function testTheGrantIsTheTierAlone(): void
    {
        $policy = new StaticAuthorizationPolicy(tierVerbs: []);

        foreach (Role::cases() as $role) {
            $this->assertFalse($policy->permits(Permission::fromString(self::READ), [$role->value]));
        }
    }
}
