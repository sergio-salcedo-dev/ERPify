<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Infrastructure\Security;

use Erpify\Iam\Identity\Infrastructure\Security\Permission;
use Erpify\Iam\Identity\Infrastructure\Security\StaticAuthorizationPolicy;
use Erpify\Shared\Access\Domain\Role;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * `document.version` is a manager's and an administrator's: `version` is no tier's verb, so the declared row is what
 * reaches MANAGER and the wildcard is what reaches ADMIN. The row is pinned on its own, with the tiers emptied, so
 * no tier can be what makes the assertion true; and holding it opens no original, so `document.download` stays
 * refused to the same manager.
 *
 * @internal
 */
#[CoversClass(StaticAuthorizationPolicy::class)]
final class StaticAuthorizationPolicyDocumentVersionTest extends TestCase
{
    private const string VERSION = 'document.version';

    #[DataProvider('provideAGrantedRoleMayFileAVersionCases')]
    public function testAGrantedRoleMayFileAVersion(string $role): void
    {
        $this->assertTrue((new StaticAuthorizationPolicy())->permits(Permission::fromString(self::VERSION), [$role]));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideAGrantedRoleMayFileAVersionCases(): iterable
    {
        yield Role::MANAGER->value => [Role::MANAGER->value];

        yield Role::ADMIN->value => [Role::ADMIN->value];
    }

    public function testTheDeclaredRowGrantsManagerWithoutAnyTier(): void
    {
        $policy = new StaticAuthorizationPolicy(tierVerbs: []);

        $this->assertTrue($policy->permits(Permission::fromString(self::VERSION), [Role::MANAGER->value]));
    }

    #[DataProvider('provideEveryOtherRoleIsDeniedCases')]
    public function testEveryOtherRoleIsDenied(string $role): void
    {
        $this->assertFalse((new StaticAuthorizationPolicy())->permits(Permission::fromString(self::VERSION), [$role]));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideEveryOtherRoleIsDeniedCases(): iterable
    {
        foreach (Role::cases() as $role) {
            if (!\in_array($role, [Role::MANAGER, Role::ADMIN], true)) {
                yield $role->value => [$role->value];
            }
        }
    }

    /**
     * @param list<string> $roles
     */
    #[DataProvider('provideARoleSetWithoutAGrantedRoleIsDeniedCases')]
    public function testARoleSetWithoutAGrantedRoleIsDenied(array $roles): void
    {
        $this->assertFalse((new StaticAuthorizationPolicy())->permits(Permission::fromString(self::VERSION), $roles));
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function provideARoleSetWithoutAGrantedRoleIsDeniedCases(): iterable
    {
        yield 'editor and audit reader' => [[Role::EDITOR->value, Role::AUDIT_READER->value]];

        yield 'viewer and editor' => [[Role::VIEWER->value, Role::EDITOR->value]];

        yield 'no role' => [[]];
    }

    public function testFilingAVersionOpensNoOriginalToAManager(): void
    {
        $this->assertFalse(
            (new StaticAuthorizationPolicy())->permits(
                Permission::fromString('document.download'),
                [Role::MANAGER->value],
            ),
        );
    }
}
