<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Invitation\Application;

use DateTimeImmutable;
use Erpify\Iam\Identity\Application\AdministrationLock;
use Erpify\Iam\Identity\Application\InviteUser;
use Erpify\Iam\Identity\Domain\Enum\IdentityStatus;
use Erpify\Iam\Identity\Domain\Exception\AdministrationNoLongerHeld;
use Erpify\Iam\Invitation\Application\SendInvitation;
use Erpify\Iam\Invitation\Application\SendInvitationEmailBestEffort;
use Erpify\Iam\Invitation\Domain\Entity\Invitation;
use Erpify\Iam\Invitation\Domain\Enum\InvitationStatus;
use Erpify\Organization\Membership\Application\GrantMembership;
use Erpify\Organization\Membership\Application\OrganizationMembers;
use Erpify\Organization\Membership\Domain\Entity\Membership;
use Erpify\Organization\Organization\Domain\Entity\Organization;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Audit\Domain\ActorContext;
use Erpify\Shared\Clock\Domain\SystemClock;
use Erpify\Shared\Token\Domain\SingleUseToken;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Shared\Validation\Application\Validator;
use Erpify\Tests\Double\Clock\FixedClock;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Unit\Iam\Identity\Application\InMemoryActiveAdministratorDirectory;
use Erpify\Tests\Unit\Iam\Identity\Application\InMemoryUserRepository;
use Erpify\Tests\Unit\Iam\Identity\Application\RecordingIdentityAddressLock;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\UserMother;
use Erpify\Tests\Unit\Organization\Membership\Application\InMemoryMembershipRepository;
use Erpify\Tests\Unit\Organization\Organization\Application\InMemoryOrganizationRepository;
use Erpify\Tests\Unit\Shared\Audit\Infrastructure\Double\FixedActorContextFactory;
use Erpify\Tests\Unit\Shared\Audit\Infrastructure\Double\RecordingAuditLogger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * The invite orchestrator provisions the INVITED identity, funnels it through {@see GrantMembership}, mints
 * the SENT invitation and delivers the raw token by email — atomically. Driven with the real Identity/Organization
 * use cases over in-memory repositories so the funnel is exercised end to end, not mocked away.
 *
 * The high object coupling is inherent to driving that real three-context funnel (Identity + Organization +
 * Invitation) with concrete collaborators instead of mocks.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
#[CoversClass(SendInvitation::class)]
final class SendInvitationTest extends TestCase
{
    private const string ORG_ID = '0190b1c2-d3e4-7f5a-8b6c-1d2e3f4a5b70';

    private const string NOW = '2026-07-13T10:00:00+00:00';

    protected function setUp(): void
    {
        parent::setUp();
        SystemClock::set(FixedClock::at(self::NOW));
    }

    #[Test]
    public function itInvitesFunnelsThroughMembershipMintsTheInvitationAndEmailsTheToken(): void
    {
        $organizations = new InMemoryOrganizationRepository();
        $organizations->save(Organization::provision(self::ORG_ID, 'ACME'));

        $memberships = new InMemoryMembershipRepository();
        $users = new InMemoryUserRepository();
        $invitations = new InMemoryInvitationRepository();
        $emailSender = new SpyInvitationEmailSender();
        $eventBus = new RecordingEventBus();

        $sendInvitation = new SendInvitation(
            new InviteUser(
                $users,
                $this->passingValidator(),
                new RecordingAuditLogger(),
                new RecordingIdentityAddressLock(),
            ),
            new GrantMembership($memberships, $organizations),
            $invitations,
            new SendInvitationEmailBestEffort($emailSender, new NullLogger()),
            $eventBus,
            new InlineTransactionManager(),
            new FixedClock(new DateTimeImmutable(self::NOW)),
            new FixedTenantContext(self::ORG_ID),
            new OrganizationMembers($memberships, new FixedTenantContext(self::ORG_ID)),
            new AdministrationLock(
                new InMemoryActiveAdministratorDirectory([]),
                new FixedActorContextFactory(ActorContext::system()),
            ),
        );

        $issued = $sendInvitation->invite('Newbie@Erpify.Test', Role::EDITOR);

        $this->assertCount(1, $users->saved);
        $invitedUser = $users->saved[0];
        $this->assertSame(IdentityStatus::INVITED, $invitedUser->status());
        $this->assertNotInstanceOf(\Erpify\Iam\Identity\Domain\HashedPassword::class, $invitedUser->passwordHash());

        $this->assertCount(1, $memberships->saved);
        $this->assertSame($invitedUser->getId(), $memberships->saved[0]->userId());
        $this->assertSame([Role::EDITOR], $memberships->saved[0]->standing()->roles);

        $this->assertCount(1, $invitations->saved);
        $invitation = $invitations->saved[0];
        $this->assertSame(InvitationStatus::SENT, $invitation->status());
        $this->assertSame($invitedUser->getId(), $invitation->invitedUserId());
        $this->assertSame(self::ORG_ID, $invitation->organizationId());

        $this->assertCount(2, $eventBus->publishedEvents);

        $this->assertCount(1, $emailSender->sent);
        $this->assertSame('newbie@erpify.test', $emailSender->sent[0]['recipient']);
        $this->assertSame($issued->acceptToken, $emailSender->sent[0]['token']);
        $this->assertStringStartsWith($invitation->getId() . '.', $issued->acceptToken);
        $this->assertTrue($issued->mailerAccepted);
    }

    /**
     * A person who exists is somebody else's to say so. What the caller can observe, the return and the mail, is what a
     * fresh address gives, and nothing of the person is read back or changed.
     */
    #[Test]
    public function anAddressAnotherOrganizationKnowsIsAnsweredAsAFreshOneAndWritesOnlyTheInvitation(): void
    {
        $person = UserMother::create();
        $personId = (string) $person->getId();
        $users = new InMemoryUserRepository($person);
        $memberships = new InMemoryMembershipRepository();
        $memberships->save(Membership::grant(
            Uuid::generate(),
            $personId,
            FixedTenantContext::OTHER_ORGANIZATION_ID,
            Role::VIEWER,
        ));
        $invitations = new InMemoryInvitationRepository();
        $emailSender = new SpyInvitationEmailSender();
        $audit = new RecordingAuditLogger();

        $issued = $this->sender($users, $memberships, $invitations, $emailSender, $audit)
            ->invite(UserMother::DEFAULT_EMAIL, Role::ADMIN)
        ;

        $this->assertSame([], $users->saved);
        $this->assertCount(1, $memberships->saved, 'the person keeps the one membership they had');
        $this->assertSame([Role::VIEWER], $memberships->saved[0]->standing()->roles);
        $this->assertSame([], $audit->records, 'a grant nobody made was recorded');
        $this->assertCount(1, $invitations->saved);
        $this->assertSame(self::ORG_ID, $invitations->saved[0]->organizationId());
        $this->assertSame($personId, $invitations->saved[0]->invitedUserId());
        $this->assertFalse($invitations->saved[0]->provisionsIdentity());
        $this->assertSame(InvitationStatus::SENT, $invitations->saved[0]->status());
        $this->assertSame(
            [['recipient' => UserMother::DEFAULT_EMAIL, 'token' => $issued->acceptToken]],
            $emailSender->sent,
        );
        $this->assertTrue($issued->mailerAccepted);
    }

    /**
     * Both an address nobody has and one another organization knows: the refusal is of the act, so it says nothing of
     * whom the address belongs to.
     */
    #[Test]
    public function anInvitationThatHandsOutAdminIsRefusedToSomebodyWhoStoppedAdministering(): void
    {
        foreach ([new InMemoryUserRepository(), new InMemoryUserRepository(UserMother::create())] as $users) {
            $invitations = new InMemoryInvitationRepository();
            $mails = new SpyInvitationEmailSender();
            $sender = $this->sender(
                $users,
                new InMemoryMembershipRepository(),
                $invitations,
                $mails,
                new RecordingAuditLogger(),
                ActorContext::forUser(Uuid::generate()),
            );

            try {
                $sender->invite(UserMother::DEFAULT_EMAIL, Role::ADMIN);
                $this->fail('Expected AdministrationNoLongerHeld.');
            } catch (AdministrationNoLongerHeld) {
                $this->assertSame([], $users->saved);
                $this->assertSame([], $invitations->saved);
                $this->assertSame([], $mails->sent);
            }
        }
    }

    #[Test]
    public function anInvitationWithoutAdminWaitsForNoAdministrator(): void
    {
        $invitations = new InMemoryInvitationRepository();

        $this->sender(
            new InMemoryUserRepository(),
            new InMemoryMembershipRepository(),
            $invitations,
            new SpyInvitationEmailSender(),
            new RecordingAuditLogger(),
            ActorContext::forUser(Uuid::generate()),
        )->invite(UserMother::DEFAULT_EMAIL, Role::EDITOR);

        $this->assertCount(1, $invitations->saved);
    }

    /**
     * Its own member or somebody it already invited is no news to it, so the address goes on to the refusal of a
     * duplicate the identity makes, which the stubbed validator lets through here.
     */
    #[Test]
    public function anAddressThisOrganizationAlreadyKnowsGoesOnToBeProvisionedAndRefused(): void
    {
        $person = UserMother::create();
        $personId = (string) $person->getId();
        $member = new InMemoryMembershipRepository();
        $member->save(Membership::grant(Uuid::generate(), $personId, self::ORG_ID));

        $invited = Invitation::toKnownIdentity(
            Uuid::generate(),
            self::ORG_ID,
            $personId,
            SingleUseToken::mint(new DateTimeImmutable('2026-07-16T10:00:00+00:00'))->token,
        );
        $known = [
            'a member' => [$member, new InMemoryInvitationRepository()],
            'invited before' => [new InMemoryMembershipRepository(), new InMemoryInvitationRepository($invited)],
        ];

        foreach ($known as $case => [$memberships, $invitations]) {
            $users = new InMemoryUserRepository($person);

            $mails = new SpyInvitationEmailSender();

            $this->sender($users, $memberships, $invitations, $mails, new RecordingAuditLogger())
                ->invite(UserMother::DEFAULT_EMAIL)
            ;

            $this->assertCount(1, $users->saved, $case);
        }
    }

    private function sender(
        InMemoryUserRepository $users,
        InMemoryMembershipRepository $memberships,
        InMemoryInvitationRepository $invitations,
        SpyInvitationEmailSender $emailSender,
        RecordingAuditLogger $audit,
        ?ActorContext $actor = null,
    ): SendInvitation {
        return new SendInvitation(
            new InviteUser($users, $this->passingValidator(), $audit, new RecordingIdentityAddressLock()),
            new GrantMembership($memberships, new InMemoryOrganizationRepository()),
            $invitations,
            new SendInvitationEmailBestEffort($emailSender, new NullLogger()),
            new RecordingEventBus(),
            new InlineTransactionManager(),
            new FixedClock(new DateTimeImmutable(self::NOW)),
            new FixedTenantContext(self::ORG_ID),
            new OrganizationMembers($memberships, new FixedTenantContext(self::ORG_ID)),
            new AdministrationLock(
                new InMemoryActiveAdministratorDirectory([]),
                new FixedActorContextFactory($actor ?? ActorContext::system()),
            ),
        );
    }

    private function passingValidator(): Validator
    {
        $inner = $this->createStub(ValidatorInterface::class);
        $inner->method('validate')->willReturn(new ConstraintViolationList());

        return new Validator($inner);
    }
}
