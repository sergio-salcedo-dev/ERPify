<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Infrastructure\Http;

use DateTimeImmutable;
use Erpify\Iam\Identity\Application\Resource\ActiveSessionView;
use Erpify\Iam\Identity\Application\Resource\MeResource;
use Erpify\Iam\Identity\Domain\Entity\TotpFactor;
use Erpify\Iam\Identity\Infrastructure\Http\MeResourceMapper;
use Erpify\Iam\Identity\Infrastructure\Security\PermissionCatalog;
use Erpify\Iam\Identity\Infrastructure\Security\PermissionResolver;
use Erpify\Iam\Identity\Infrastructure\Security\SecurityUser;
use Erpify\Iam\Identity\Infrastructure\Security\StaticAuthorizationPolicy;
use Erpify\Tests\Unit\Iam\Identity\Application\InMemoryTotpFactorRepository;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\TotpFactorMother;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\UserMother;
use Erpify\Tests\Unit\Iam\Identity\Infrastructure\Security\ActiveMemberships;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * What `GET /me` says about the caller's own second factor: whether one is ENABLED, which is what tells the client to
 * ask for a code beside the password on every re-proof, and nothing more.
 *
 * @internal
 */
#[CoversClass(MeResourceMapper::class)]
#[CoversClass(MeResource::class)]
final class MeResourceMapperSecondFactorTest extends TestCase
{
    public function testAnIdentityWithoutAFactorIsNotAskedForACode(): void
    {
        $this->assertFalse($this->secondFactorEnabled());
    }

    /**
     * A pending enrolment gates nothing — the re-proofs ask for no code until it is confirmed — so it reads as none.
     */
    public function testAPendingEnrolmentReadsAsNoFactor(): void
    {
        $this->assertFalse($this->secondFactorEnabled(TotpFactorMother::pendingFor(UserMother::DEFAULT_ID)));
    }

    public function testAnEnabledFactorIsStated(): void
    {
        $this->assertTrue($this->secondFactorEnabled(TotpFactorMother::enabledFor(UserMother::DEFAULT_ID)));
    }

    /**
     * A locked second step is still an enabled factor: every re-proof still needs a code, and a recovery code is the
     * one a locked step accepts. Whether it is locked is not this view's business.
     */
    public function testALockedFactorIsStillEnabledAndTheLockIsNotStated(): void
    {
        $locked = TotpFactorMother::enabledFor(UserMother::DEFAULT_ID);

        for ($refusal = 0; $refusal < TotpFactor::MAX_FAILED_CODES; ++$refusal) {
            $locked->recordRefusedCode(new DateTimeImmutable('2026-11-28T12:00:00+00:00'));
        }

        $resource = $this->mapper($locked)->toResource(new SecurityUser(UserMother::create()), $this->session());

        $this->assertTrue($resource->secondFactorEnabled);
        $this->assertSame(
            [
                'id',
                'email',
                'roles',
                'permissions',
                'hasAvatar',
                'secondFactorEnabled',
                'memberships',
                'chooseOrganization',
                'sessionTag',
            ],
            \array_keys(\get_object_vars($resource)),
        );
        $this->assertStringNotContainsString(
            TotpFactorMother::PLACEHOLDER_CIPHERTEXT,
            \json_encode($resource, JSON_THROW_ON_ERROR),
        );
    }

    private function secondFactorEnabled(TotpFactor ...$factors): bool
    {
        $person = new SecurityUser(UserMother::create());

        return $this->mapper(...$factors)->toResource($person, $this->session())->secondFactorEnabled;
    }

    private function session(): ActiveSessionView
    {
        return new ActiveSessionView([], false, '0123456789abcdef');
    }

    private function mapper(TotpFactor ...$factors): MeResourceMapper
    {
        return new MeResourceMapper(
            new PermissionResolver(new PermissionCatalog(), new StaticAuthorizationPolicy()),
            new InMemoryTotpFactorRepository(...$factors),
            ActiveMemberships::of(UserMother::DEFAULT_ID),
        );
    }
}
