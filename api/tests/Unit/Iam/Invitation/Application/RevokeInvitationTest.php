<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Invitation\Application;

use Erpify\Iam\Invitation\Application\RecordInvitationAudit;
use Erpify\Iam\Invitation\Application\RevokeInvitation;
use Erpify\Iam\Invitation\Domain\Entity\Invitation;
use Erpify\Iam\Invitation\Domain\Enum\InvitationStatus;
use Erpify\Iam\Invitation\Domain\Event\InvitationRevoked;
use Erpify\Iam\Invitation\Domain\Exception\InvalidInvitationTransition;
use Erpify\Iam\Invitation\Domain\Exception\InvitationNotFound;
use Erpify\Iam\Invitation\Domain\Exception\RevocableInvitationNotFound;
use Erpify\Shared\Audit\Domain\AuditLevel;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Unit\Iam\Invitation\Domain\Entity\Mother\InvitationMother;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Two ways in: the console command holds the invitation's own id, the register the id of the row it shows.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") every collaborator is a double of its own
 */
#[CoversClass(RevokeInvitation::class)]
#[CoversClass(RevocableInvitationNotFound::class)]
#[CoversClass(RecordInvitationAudit::class)]
final class RevokeInvitationTest extends TestCase
{
    private RecordingEventBus $eventBus;

    private TransactionObservingAuditLogger $audit;

    private CountingTransactionManager $transactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->transactions = new CountingTransactionManager();
        $this->audit = new TransactionObservingAuditLogger($this->transactions);
        $this->eventBus = new RecordingEventBus();
    }

    #[Test]
    #[DataProvider('provideEitherWayInCases')]
    public function itEndsThePendingInvitationAndSaysSo(string $entry): void
    {
        $invitation = InvitationMother::pending();
        $invitations = new InMemoryInvitationRepository($invitation);

        $this->revoke($invitations, $entry, $invitation);

        $this->assertSame(InvitationStatus::REVOKED, $invitation->status());
        $this->assertSame([$invitation], $invitations->saved);
        $this->assertSame([], $invitations->unlockedReads, 'an accept in flight could commit after an unlocked read');
        $this->assertCount(1, $this->eventBus->publishedEvents);
        $this->assertInstanceOf(InvitationRevoked::class, $this->eventBus->publishedEvents[0]);

        $this->assertCount(1, $this->audit->records);
        $record = $this->audit->records[0];
        $this->assertSame('INVITATION_REVOKED', $record['action']);
        $this->assertSame(AuditLevel::SECURITY, $record['level']);
        $this->assertSame('Invitation', $record['resource']?->type);
        $this->assertSame(InvitationMother::DEFAULT_ID, $record['resource']->id);
        $this->assertSame([], $record['metadata']);
        $this->assertTrue($record['inTransaction']);
    }

    #[Test]
    #[DataProvider('provideEitherWayInCases')]
    public function anotherOrganizationsIsNotFoundAndStays(string $entry): void
    {
        $invitation = InvitationMother::pending(organizationId: FixedTenantContext::OTHER_ORGANIZATION_ID);

        try {
            $this->revoke(new InMemoryInvitationRepository($invitation), $entry, $invitation);
            $this->fail($entry . " reached another organization's invitation");
        } catch (InvitationNotFound|RevocableInvitationNotFound) {
            $this->assertSame(InvitationStatus::SENT, $invitation->status());
            $this->assertSame([], $this->eventBus->publishedEvents);
            $this->assertSame([], $this->audit->records);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideEitherWayInCases(): iterable
    {
        yield 'by its own id' => ['revoke'];
        yield 'by the row the register shows' => ['revokeForInvitedUser'];
    }

    #[Test]
    public function oneThatWasAcceptedIsNoLongerInTheRegisterAsPending(): void
    {
        $personId = Uuid::generate();

        try {
            $this->revoker(new InMemoryInvitationRepository(InvitationMother::acceptedBy($personId)))
                ->revokeForInvitedUser($personId)
            ;
            $this->fail('Expected RevocableInvitationNotFound.');
        } catch (RevocableInvitationNotFound $revocableInvitationNotFound) {
            $this->assertSame('revocable-invitation-not-found', $revocableInvitationNotFound->type());
            $this->assertSame([], $this->audit->records);
        }
    }

    #[Test]
    public function oneThatWasAcceptedIsRefusedByItsOwnId(): void
    {
        $accepted = InvitationMother::acceptedBy(Uuid::generate(), InvitationMother::DEFAULT_ID);

        $this->expectException(InvalidInvitationTransition::class);

        $this->revoker(new InMemoryInvitationRepository($accepted))->revoke(InvitationMother::DEFAULT_ID);
    }

    private function revoke(InMemoryInvitationRepository $invitations, string $entry, Invitation $invitation): void
    {
        $revoker = $this->revoker($invitations);

        match ($entry) {
            'revoke' => $revoker->revoke((string) $invitation->getId()),
            default => $revoker->revokeForInvitedUser($invitation->invitedUserId()),
        };
    }

    private function revoker(InMemoryInvitationRepository $invitations): RevokeInvitation
    {
        return new RevokeInvitation(
            $invitations,
            $this->eventBus,
            $this->transactions,
            new RecordInvitationAudit($this->audit),
            new FixedTenantContext(),
        );
    }
}
