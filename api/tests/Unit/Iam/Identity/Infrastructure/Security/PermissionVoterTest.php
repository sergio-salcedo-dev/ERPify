<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Infrastructure\Security;

use Erpify\Iam\Identity\Infrastructure\Security\PermissionCatalog;
use Erpify\Iam\Identity\Infrastructure\Security\PermissionVoter;
use Erpify\Iam\Identity\Infrastructure\Security\SecurityUser;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\UserMother;
use Erpify\Tests\Unit\Iam\Identity\Infrastructure\Security\Fixtures\RecordingAuthorizationPolicy;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;

/**
 * @internal
 */
#[CoversClass(PermissionVoter::class)]
final class PermissionVoterTest extends TestCase
{
    private const string SOMEBODY_ELSE = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a02';

    #[DataProvider('provideItAbstainsOnAttributesTheCatalogDoesNotPublishCases')]
    public function testItAbstainsOnAttributesTheCatalogDoesNotPublish(string $attribute): void
    {
        $policy = new RecordingAuthorizationPolicy(true);
        $voter = $this->voter($policy, Role::AUDIT_READER);
        $token = $this->tokenOf(UserMother::DEFAULT_ID);

        $this->assertSame(VoterInterface::ACCESS_ABSTAIN, $voter->vote($token, null, [$attribute]));
        // The stronger invariant: a non-permission attribute never reaches the policy at all.
        $this->assertSame([], $policy->calls);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideItAbstainsOnAttributesTheCatalogDoesNotPublishCases(): iterable
    {
        yield 'a role attribute' => ['ROLE_AUDIT_READER'];
        yield 'an authentication attribute' => ['IS_AUTHENTICATED_FULLY'];
        yield 'the public marker' => ['PUBLIC_ACCESS'];
        // Dotted like a permission, published by nobody: claiming it would let the tier policy's grant of an
        // unknown resource overrule another voter's denial under the affirmative strategy.
        yield 'a dotted attribute no catalog publishes' => ['featureFlag.read'];
        yield 'an unpublished action on a published resource' => ['bank.approve'];
    }

    public function testItGrantsOrDeniesPermissionShapedAttributesFollowingThePolicy(): void
    {
        $token = $this->tokenOf(UserMother::DEFAULT_ID);
        $membership = ActiveMemberships::of(UserMother::DEFAULT_ID, Role::VIEWER);

        $granting = new PermissionVoter(new RecordingAuthorizationPolicy(true), new PermissionCatalog(), $membership);
        $denying = new PermissionVoter(new RecordingAuthorizationPolicy(false), new PermissionCatalog(), $membership);

        $this->assertSame(VoterInterface::ACCESS_GRANTED, $granting->vote($token, null, ['bank.read']));
        $this->assertSame(VoterInterface::ACCESS_DENIED, $denying->vote($token, null, ['bank.write']));
    }

    public function testItHandsThePolicyTheRolesOfTheMembershipAndThePermission(): void
    {
        $policy = new RecordingAuthorizationPolicy(true);
        $voter = $this->voter($policy, Role::VIEWER, Role::AUDIT_READER);

        $voter->vote($this->tokenOf(UserMother::DEFAULT_ID), null, ['bank.read']);

        $this->assertSame([['VIEWER', 'AUDIT_READER']], \array_column($policy->calls, 'roles'));
        $this->assertSame(
            ['bank.read'],
            \array_map(static fn (array $call): string => $call['permission']->toString(), $policy->calls),
        );
    }

    /**
     * A token outlives the withdrawal of a role, so what it names is never read.
     */
    public function testTheRolesATokenNamesAreNotRead(): void
    {
        $policy = new RecordingAuthorizationPolicy(false);
        $token = $this->createStub(TokenInterface::class);
        $token->method('getUser')->willReturn(new SecurityUser(UserMother::create()));
        $token->method('getRoleNames')->willReturn(['ROLE_ADMIN', 'ADMIN']);

        $this->voter($policy, Role::VIEWER)->vote($token, null, ['bank.read']);

        $this->assertSame([['VIEWER']], \array_column($policy->calls, 'roles'));
    }

    /**
     * Nobody admitted, or somebody other than the person admitted, holds no role: the attribute is denied, never
     * decided from what was bound for somebody else.
     */
    public function testWithNoMembershipBoundForThePersonThePolicyIsGivenNoRole(): void
    {
        $policy = new RecordingAuthorizationPolicy(false);
        $unbound = new PermissionVoter($policy, new PermissionCatalog(), ActiveMemberships::ofNobody());

        $unbound->vote($this->tokenOf(UserMother::DEFAULT_ID), null, ['bank.read']);
        $this->voter($policy, Role::ADMIN)->vote($this->tokenOf(self::SOMEBODY_ELSE), null, ['bank.read']);
        $this->voter($policy, Role::ADMIN)->vote($this->createStub(TokenInterface::class), null, ['bank.read']);

        $this->assertSame([[], [], []], \array_column($policy->calls, 'roles'));
    }

    public function testTheDecisionIsIndependentOfTheSubject(): void
    {
        // ABAC drift would make the vote (or what the voter delegates to the policy) depend on the subject.
        // Under a denying policy a subject-gated `return GRANTED` branch would diverge from the null case, so
        // asserting every subject yields the identical outcome proves the decision is a function of
        // (attribute, roles) alone. This holds for a subject of any shape and needs no knowledge of the
        // parameter's name, so it stands even if the voter's subject parameter were renamed.
        $outcomes = \array_map(
            fn (mixed $subject): array => $this->voteOutcome('bank.read', $subject),
            [null, new stdClass(), (object) ['id' => 'row-7', 'ownerId' => 'someone-else']],
        );

        foreach ($outcomes as $outcome) {
            $this->assertSame($outcomes[0], $outcome);
        }
    }

    /**
     * The vote plus the full shape of every call the voter delegated to the policy (roles handed over and the
     * permission built), for one authorization under the given subject. Equality of this tuple across
     * subjects is the subject-independence property.
     *
     * @return array{vote: int, roles: list<list<string>>, permissions: list<string>}
     */
    private function voteOutcome(string $attribute, mixed $subject): array
    {
        $policy = new RecordingAuthorizationPolicy(false);
        $voter = $this->voter($policy, Role::VIEWER);

        $vote = $voter->vote($this->tokenOf(UserMother::DEFAULT_ID), $subject, [$attribute]);

        return [
            'vote' => $vote,
            'roles' => \array_column($policy->calls, 'roles'),
            'permissions' => \array_map(
                static fn (array $call): string => $call['permission']->toString(),
                $policy->calls,
            ),
        ];
    }

    private function voter(RecordingAuthorizationPolicy $policy, Role ...$roles): PermissionVoter
    {
        return new PermissionVoter(
            $policy,
            new PermissionCatalog(),
            ActiveMemberships::of(UserMother::DEFAULT_ID, ...$roles),
        );
    }

    private function tokenOf(string $userId): TokenInterface
    {
        $token = $this->createStub(TokenInterface::class);
        $token->method('getUser')->willReturn(new SecurityUser(UserMother::create(id: $userId)));

        return $token;
    }
}
