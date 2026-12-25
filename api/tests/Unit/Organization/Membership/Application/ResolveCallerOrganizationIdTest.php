<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Organization\Membership\Application;

use Erpify\Organization\Membership\Application\FindUserOrganizationId;
use Erpify\Organization\Membership\Application\ResolveCallerOrganizationId;
use Erpify\Organization\Membership\Domain\Entity\Membership;
use Erpify\Organization\Membership\Domain\Exception\CallerOrganizationNotFound;
use Erpify\Organization\Membership\Domain\Exception\MembershipCardinalityViolated;
use Erpify\Shared\Uuid\Domain\Uuid;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(ResolveCallerOrganizationId::class)]
#[CoversClass(CallerOrganizationNotFound::class)]
final class ResolveCallerOrganizationIdTest extends TestCase
{
    public function testItResolvesTheOrganizationOfTheCaller(): void
    {
        $callerId = Uuid::generate();
        $organizationId = Uuid::generate();
        $memberships = new InMemoryMembershipRepository();
        $memberships->save(Membership::grant(Uuid::generate(), Uuid::generate(), Uuid::generate()));
        $memberships->save(Membership::grant(Uuid::generate(), $callerId, $organizationId));

        $this->assertSame($organizationId, $this->resolver($memberships)->of($callerId));
    }

    public function testACallerWithNoMembershipIsRefusedWithTheOneTypeEveryReadAnswers(): void
    {
        try {
            $this->resolver(new InMemoryMembershipRepository())->of(Uuid::generate());
            $this->fail('A caller with no membership must be refused.');
        } catch (CallerOrganizationNotFound $refusal) {
            $this->assertSame('organization-not-found', $refusal->type());
            $this->assertSame([], $refusal->context());
        }
    }

    public function testSeveralMembershipsAreRefusedRatherThanResolved(): void
    {
        $callerId = Uuid::generate();
        $memberships = new InMemoryMembershipRepository();
        $memberships->save(Membership::grant(Uuid::generate(), $callerId, Uuid::generate()));
        $memberships->save(Membership::grant(Uuid::generate(), $callerId, Uuid::generate()));

        $this->expectException(MembershipCardinalityViolated::class);

        $this->resolver($memberships)->of($callerId);
    }

    private function resolver(InMemoryMembershipRepository $memberships): ResolveCallerOrganizationId
    {
        return new ResolveCallerOrganizationId(new FindUserOrganizationId($memberships));
    }
}
