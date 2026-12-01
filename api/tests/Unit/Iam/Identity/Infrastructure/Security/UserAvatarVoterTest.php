<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Infrastructure\Security;

use Erpify\Iam\Identity\Domain\Entity\User;
use Erpify\Iam\Identity\Infrastructure\Security\PermissionCatalog;
use Erpify\Iam\Identity\Infrastructure\Security\SecurityUser;
use Erpify\Iam\Identity\Infrastructure\Security\UserAvatarVoter;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\UserMother;
use Erpify\Tests\Unit\Iam\Identity\Infrastructure\Security\Fixtures\ScriptedAccessDecisionManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authentication\Token\NullToken;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;

/**
 * Who may read an avatar: the user themself, or a caller the decision manager grants `users.read`. The owner branch
 * never asks the manager at all, so an owner is never at the mercy of a role they do not hold; any other caller is
 * exactly as allowed as that one permission says, and nothing else about the target changes it.
 *
 * @internal
 */
#[CoversClass(UserAvatarVoter::class)]
final class UserAvatarVoterTest extends TestCase
{
    private const string OTHER_ID = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a99';

    public function testTheUserThemselfIsGrantedWithoutAnyPermissionBeingAsked(): void
    {
        $manager = $this->manager(false);

        $token = $this->tokenFor(UserMother::create());

        $vote = $this->voter($manager)->vote($token, UserMother::DEFAULT_ID, [UserAvatarVoter::READ]);

        $this->assertSame(VoterInterface::ACCESS_GRANTED, $vote);
        $this->assertSame([], $manager->asked);
    }

    public function testTheOwnerComparisonIgnoresTheCaseOfTheTargetAsTheCallerSpelledIt(): void
    {
        $vote = $this->voter($this->manager(false))
            ->vote($this->tokenFor(UserMother::create()), \strtoupper(UserMother::DEFAULT_ID), [UserAvatarVoter::READ])
        ;

        $this->assertSame(VoterInterface::ACCESS_GRANTED, $vote);
    }

    public function testAnotherUserIsGrantedExactlyWhenTheManagerGrantsUsersRead(): void
    {
        $granting = $this->manager(true);
        $refusing = $this->manager(false);
        $token = $this->tokenFor(UserMother::create(roles: [Role::ADMIN]));

        $this->assertSame(
            VoterInterface::ACCESS_GRANTED,
            $this->voter($granting)->vote($token, self::OTHER_ID, [UserAvatarVoter::READ]),
        );
        $this->assertSame(
            VoterInterface::ACCESS_DENIED,
            $this->voter($refusing)->vote($token, self::OTHER_ID, [UserAvatarVoter::READ]),
        );
        $this->assertSame([['users.read']], $granting->asked);
        $this->assertSame([['users.read']], $refusing->asked);
    }

    public function testACallerTheTokenDoesNotIdentifyAsAUserNeverTakesTheOwnerBranch(): void
    {
        $manager = $this->manager(false);

        $vote = $this->voter($manager)->vote(new NullToken(), UserMother::DEFAULT_ID, [UserAvatarVoter::READ]);

        $this->assertSame(VoterInterface::ACCESS_DENIED, $vote);
        $this->assertSame([['users.read']], $manager->asked, 'refused on the permission alone');
    }

    public function testItAbstainsOnEveryOtherAttributeAndOnANonStringSubject(): void
    {
        $token = $this->tokenFor(UserMother::create());
        $voter = $this->voter($this->manager(true));

        $this->assertSame(VoterInterface::ACCESS_ABSTAIN, $voter->vote($token, UserMother::DEFAULT_ID, ['users.read']));
        $this->assertSame(VoterInterface::ACCESS_ABSTAIN, $voter->vote($token, null, [UserAvatarVoter::READ]));
        $this->assertSame(VoterInterface::ACCESS_ABSTAIN, $voter->vote($token, ['id'], [UserAvatarVoter::READ]));
    }

    /**
     * The permission voter claims exactly what the catalog publishes, so an attribute the catalog does not list is one
     * it abstains on and the two voters never contend over it; and the permission this voter asks the manager for is
     * one the catalog does publish, so renaming `users.read` turns this red instead of silently denying every
     * administrator the owner route.
     */
    public function testThePermissionVoterAbstainsOnTheAttributeAndTheCatalogPublishesTheOneItAsksFor(): void
    {
        $catalog = new PermissionCatalog();

        $this->assertFalse($catalog->contains(UserAvatarVoter::READ));
        $this->assertTrue($catalog->contains('users.read'));
    }

    private function voter(ScriptedAccessDecisionManager $manager): UserAvatarVoter
    {
        return new UserAvatarVoter($manager);
    }

    private function tokenFor(User $user): TokenInterface
    {
        return new UsernamePasswordToken(new SecurityUser($user), 'main', ['ROLE_ADMIN']);
    }

    private function manager(bool $grants): ScriptedAccessDecisionManager
    {
        return new ScriptedAccessDecisionManager($grants);
    }
}
