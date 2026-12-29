<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Invitation\Application;

use DateTimeImmutable;
use Erpify\Iam\Identity\Application\RecordInvitationAudit;
use Erpify\Iam\Identity\Domain\Entity\User;
use Erpify\Iam\Identity\Domain\Enum\IdentityStatus;
use Erpify\Iam\Identity\Domain\HashedPassword;
use Erpify\Iam\Invitation\Application\RevokeInvitation;
use Erpify\Iam\Invitation\Domain\Entity\Invitation;
use Erpify\Iam\Invitation\Domain\Enum\InvitationStatus;
use Erpify\Organization\Membership\Application\PurgeUserMembership;
use Erpify\Organization\Membership\Domain\Entity\Membership;
use Erpify\Shared\Token\Domain\SingleUseToken;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Unit\Iam\Identity\Application\InMemoryUserRepository;
use Erpify\Tests\Unit\Organization\Membership\Application\InMemoryMembershipRepository;
use Erpify\Tests\Unit\Shared\Audit\Infrastructure\Double\RecordingAuditLogger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * What a revocation does to the membership the invitation granted: a person who never accepted belongs to no
 * organization, and a person who did accept keeps theirs whatever stray invitation is pulled afterwards.
 *
 * The coupling is the three aggregates one revocation spans, not a class doing several jobs.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
#[CoversClass(RevokeInvitation::class)]
final class RevokeInvitationMembershipTest extends TestCase
{
    private const string INVITATION_ID = '0190b1c2-d3e4-7f5a-8b6c-1d2e3f4a5b80';

    private const string USER_ID = '0190b1c2-d3e4-7f5a-8b6c-1d2e3f4a5b81';

    private const string OTHER_USER_ID = '0190b1c2-d3e4-7f5a-8b6c-1d2e3f4a5b84';

    private const string ORG_ID = '0190b1c2-d3e4-7f5a-8b6c-1d2e3f4a5b82';

    #[Test]
    public function itRemovesTheMembershipOfAnInviteeWhoNeverAccepted(): void
    {
        $memberships = $this->membershipsOf(self::USER_ID, self::OTHER_USER_ID);

        $this->revoker(User::invite(self::USER_ID, 'invitee@erpify.test'), $memberships)
            ->revokeForInvitedUser(self::USER_ID)
        ;

        $this->assertNotInstanceOf(Membership::class, $memberships->findByUserId(self::USER_ID));
        $this->assertInstanceOf(Membership::class, $memberships->findByUserId(self::OTHER_USER_ID));
    }

    #[Test]
    public function itRemovesTheMembershipWhenTheInvitationIsRevokedById(): void
    {
        $memberships = $this->membershipsOf(self::USER_ID);

        $this->revoker(User::invite(self::USER_ID, 'invitee@erpify.test'), $memberships)->revoke(self::INVITATION_ID);

        $this->assertSame([], $memberships->saved);
    }

    #[Test]
    public function itKeepsTheMembershipOfAPersonWhoIsAlreadyInService(): void
    {
        // A live invitation left beside an active identity is a desync, and it still has to be revocable. Taking
        // the membership with it would lock a working member out at their next sign-in.
        $user = User::invite(self::USER_ID, 'member@erpify.test');
        $user->activate(HashedPassword::fromHash('hashed-password-placeholder'));

        $memberships = $this->membershipsOf(self::USER_ID);
        $leftover = $this->sentInvitation();

        $this->revoker($user, $memberships, $leftover)->revokeForInvitedUser(self::USER_ID);

        $this->assertSame(InvitationStatus::REVOKED, $leftover->status());
        $this->assertSame(IdentityStatus::ACTIVE, $user->status());
        $this->assertInstanceOf(Membership::class, $memberships->findByUserId(self::USER_ID));
    }

    /**
     * The person was already somebody else's when this organization invited them: it takes back its link, and neither
     * the identity nor the membership is its to withdraw, pending or not.
     */
    #[Test]
    public function itTakesBackOnlyTheLinkOfSomebodyItDidNotProvision(): void
    {
        $user = User::invite(self::USER_ID, 'invitee@erpify.test');
        $memberships = $this->membershipsOf(self::USER_ID);
        $invitation = Invitation::toKnownIdentity(
            self::INVITATION_ID,
            self::ORG_ID,
            self::USER_ID,
            SingleUseToken::mint(new DateTimeImmutable('2026-07-16T10:00:00+00:00'))->token,
        );
        $invitation->markSent();

        $this->revoker($user, $memberships, $invitation)->revokeForInvitedUser(self::USER_ID);

        $this->assertSame(InvitationStatus::REVOKED, $invitation->status());
        $this->assertSame(IdentityStatus::INVITED, $user->status());
        $this->assertInstanceOf(Membership::class, $memberships->findByUserId(self::USER_ID));
    }

    private function revoker(
        User $user,
        InMemoryMembershipRepository $memberships,
        ?Invitation $invitation = null,
    ): RevokeInvitation {
        $users = new InMemoryUserRepository($user);

        return new RevokeInvitation(
            new InMemoryInvitationRepository($invitation ?? $this->sentInvitation()),
            $users,
            new PurgeUserMembership($memberships),
            new RecordingEventBus(),
            new CountingTransactionManager(),
            new RecordInvitationAudit($users, new RecordingAuditLogger(), new InlineTransactionManager()),
            new FixedTenantContext(self::ORG_ID),
        );
    }

    private function membershipsOf(string ...$userIds): InMemoryMembershipRepository
    {
        $memberships = new InMemoryMembershipRepository();

        foreach ($userIds as $userId) {
            $memberships->save(Membership::grant(Uuid::generate(), $userId, self::ORG_ID));
        }

        return $memberships;
    }

    private function sentInvitation(): Invitation
    {
        $generated = SingleUseToken::mint(new DateTimeImmutable('2026-07-16T10:00:00+00:00'));
        $invitation = Invitation::create(self::INVITATION_ID, self::ORG_ID, self::USER_ID, $generated->token);
        $invitation->markSent();
        $invitation->pullDomainEvents();

        return $invitation;
    }
}
