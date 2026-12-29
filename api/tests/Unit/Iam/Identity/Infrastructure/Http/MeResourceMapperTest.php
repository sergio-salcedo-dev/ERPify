<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Infrastructure\Http;

use Erpify\Iam\Identity\Application\Resource\ActiveSessionView;
use Erpify\Iam\Identity\Application\Resource\MembershipResource;
use Erpify\Iam\Identity\Infrastructure\Http\MeResourceMapper;
use Erpify\Iam\Identity\Infrastructure\Security\Permission;
use Erpify\Iam\Identity\Infrastructure\Security\PermissionCatalog;
use Erpify\Iam\Identity\Infrastructure\Security\PermissionResolver;
use Erpify\Iam\Identity\Infrastructure\Security\SecurityUser;
use Erpify\Iam\Identity\Infrastructure\Security\StaticAuthorizationPolicy;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Tests\Unit\Iam\Identity\Application\InMemoryTotpFactorRepository;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\UserMother;
use Erpify\Tests\Unit\Iam\Identity\Infrastructure\Security\ActiveMemberships;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(MeResourceMapper::class)]
final class MeResourceMapperTest extends TestCase
{
    public function testItMapsIdEmailAndTheRolesOfTheMembership(): void
    {
        $user = new SecurityUser(UserMother::create());

        $resource = $this->mapper(Role::ADMIN, Role::AUDIT_READER)->toResource($user, $this->session());

        $this->assertSame(UserMother::DEFAULT_ID, $resource->id);
        $this->assertSame(UserMother::DEFAULT_EMAIL, $resource->email);
        $this->assertSame(['ADMIN', 'AUDIT_READER'], $resource->roles);
    }

    public function testItDerivesThePermissionSetFromTheRolesOfTheMembership(): void
    {
        $user = new SecurityUser(UserMother::create());

        $resource = $this->mapper(Role::ADMIN)->toResource($user, $this->session());

        $expected = \array_map(
            static fn (Permission $permission): string => $permission->toString(),
            (new PermissionCatalog())->all(),
        );
        $this->assertSame($expected, $resource->permissions);
    }

    /**
     * `VIEWER` holds the read tier and nothing of the identity plane, so `/me` never advertises a `users.*`
     * capability to it. The organization's profile is a tier read; the people in it are not.
     */
    public function testItMapsARoleThatHoldsNoIdentityPermissions(): void
    {
        $user = new SecurityUser(UserMother::create());

        $resource = $this->mapper(Role::VIEWER)->toResource($user, $this->session());

        $this->assertSame(['bank.read', 'bankAccount.read', 'organization.read'], $resource->permissions);
    }

    /**
     * The flag is read off the identity the firewall just reloaded, so it is the row's current state and not a
     * value carried in the session. An identity that never set an avatar reports none.
     */
    public function testItReportsNoAvatarForAnIdentityThatHoldsNone(): void
    {
        $user = new SecurityUser(UserMother::create());

        $this->assertFalse($this->mapper()->toResource($user, $this->session())->hasAvatar);
    }

    public function testItReportsAnAvatarHeldAndNeverWhichImageItIs(): void
    {
        $imageId = '0190f300-0000-7000-8000-000000000001';
        $identity = UserMother::create();
        $identity->changeAvatar($imageId);

        $resource = $this->mapper()->toResource(new SecurityUser($identity), $this->session());

        $this->assertTrue($resource->hasAvatar);
        $this->assertStringNotContainsString($imageId, \json_encode($resource, JSON_THROW_ON_ERROR));
    }

    public function testItReportsNoAvatarOnceItWasRemoved(): void
    {
        $identity = UserMother::create();
        $identity->changeAvatar('0190f300-0000-7000-8000-000000000001');
        $identity->changeAvatar(null);

        $this->assertFalse($this->mapper()->toResource(new SecurityUser($identity), $this->session())->hasAvatar);
    }

    public function testItCarriesWhatTheSessionIs(): void
    {
        $membership = new MembershipResource('0190f300-0000-7000-8000-000000000002', 'Acme', true);
        $view = new ActiveSessionView([$membership], true, 'fedcba9876543210');

        $resource = $this->mapper()->toResource(new SecurityUser(UserMother::create()), $view);

        $this->assertSame([$membership], $resource->memberships);
        $this->assertTrue($resource->chooseOrganization);
        $this->assertSame('fedcba9876543210', $resource->sessionTag);
    }

    private function session(): ActiveSessionView
    {
        return new ActiveSessionView([], false, '0123456789abcdef');
    }

    private function mapper(Role ...$roles): MeResourceMapper
    {
        return new MeResourceMapper(
            new PermissionResolver(new PermissionCatalog(), new StaticAuthorizationPolicy()),
            new InMemoryTotpFactorRepository(),
            ActiveMemberships::of(UserMother::DEFAULT_ID, ...$roles),
        );
    }
}
