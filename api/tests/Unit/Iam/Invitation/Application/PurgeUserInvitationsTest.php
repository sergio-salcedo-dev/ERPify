<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Invitation\Application;

use Erpify\Iam\Invitation\Application\PurgeUserInvitations;
use Erpify\Shared\Uuid\Domain\InvalidUuidException;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Unit\Iam\Invitation\Domain\Entity\Mother\InvitationMother;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(PurgeUserInvitations::class)]
final class PurgeUserInvitationsTest extends TestCase
{
    public function testDeletesEveryInvitationThatNamesThePersonAndNoOther(): void
    {
        $userId = Uuid::generate();
        $other = Uuid::generate();
        $invitations = new InMemoryInvitationRepository(
            InvitationMother::acceptedBy($userId),
            InvitationMother::acceptedBy($userId),
            InvitationMother::acceptedBy($other),
        );

        $this->assertSame(2, $this->purge($invitations)->purge($userId));
        $this->assertSame(1, $invitations->deleteAllForInvitedUser($other));
    }

    /** A pending row is shown by an id of its own, and whoever erases what they see there ends it. */
    public function testDeletesThePendingInvitationShownByTheId(): void
    {
        $pending = InvitationMother::pending();

        $this->assertSame(
            1,
            $this->purge(new InMemoryInvitationRepository($pending))->purge($pending->invitedUserId()),
        );
    }

    public function testThePendingOneToAnAddressIsThatOfTheOrganizationInContext(): void
    {
        $ours = InvitationMother::pending();
        $theirs = InvitationMother::pending(
            Uuid::generate(),
            organizationId: FixedTenantContext::OTHER_ORGANIZATION_ID,
        );
        $toSomebodyElse = InvitationMother::pending(Uuid::generate(), 'somebody-else@erpify.test');
        $invitations = new InMemoryInvitationRepository($ours, $theirs, $toSomebodyElse);

        $this->assertSame(1, $this->purge($invitations)->purgePendingTo(InvitationMother::DEFAULT_ADDRESS));

        $this->assertNull($invitations->findByIdFresh((string) $ours->getId()));
        $this->assertSame($theirs, $invitations->findByIdFresh((string) $theirs->getId()));
        $this->assertSame($toSomebodyElse, $invitations->findByIdFresh((string) $toSomebodyElse->getId()));
    }

    public function testEveryPendingOneToAnAddressIsWhicheverOrganizationSentIt(): void
    {
        $invitations = new InMemoryInvitationRepository(
            InvitationMother::pending(),
            InvitationMother::pending(Uuid::generate(), organizationId: FixedTenantContext::OTHER_ORGANIZATION_ID),
            InvitationMother::pending(Uuid::generate(), 'somebody-else@erpify.test'),
        );

        $this->assertSame(2, $this->purge($invitations)->purgeEveryPendingTo(InvitationMother::DEFAULT_ADDRESS));
        $this->assertSame(1, $invitations->deleteEveryPendingTo('somebody-else@erpify.test'));
    }

    public function testAUserWithNoInvitationDeletesNothing(): void
    {
        $this->assertSame(0, $this->purge(new InMemoryInvitationRepository())->purge(Uuid::generate()));
    }

    public function testRejectsAMalformedUserIdBeforeTouchingTheStore(): void
    {
        $invitations = new InMemoryInvitationRepository();

        try {
            $this->purge($invitations)->purge('not-a-uuid');
            $this->fail('A malformed id reached the store instead of being refused at the edge.');
        } catch (InvalidUuidException) {
            $this->assertSame([], $invitations->deleteAllForInvitedUserCalls);
        }
    }

    private function purge(InMemoryInvitationRepository $invitations): PurgeUserInvitations
    {
        return new PurgeUserInvitations($invitations, new FixedTenantContext());
    }
}
