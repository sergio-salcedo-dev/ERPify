<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Invitation\Application;

use DateTimeImmutable;
use Erpify\Iam\Invitation\Application\InvitationEmailSender;
use Erpify\Iam\Invitation\Application\IssuedInvitation;
use Erpify\Iam\Invitation\Application\RecordInvitationAudit;
use Erpify\Iam\Invitation\Application\ResendInvitation;
use Erpify\Iam\Invitation\Application\SendInvitationEmailBestEffort;
use Erpify\Iam\Invitation\Domain\Entity\Invitation;
use Erpify\Iam\Invitation\Domain\Enum\InvitationStatus;
use Erpify\Iam\Invitation\Domain\Event\InvitationResent;
use Erpify\Iam\Invitation\Domain\Exception\InvitationNotFound;
use Erpify\Iam\Invitation\Domain\Exception\ResendableInvitationNotFound;
use Erpify\Shared\Audit\Domain\AuditLevel;
use Erpify\Shared\Clock\Domain\SystemClock;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Double\Clock\FixedClock;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Unit\Iam\Invitation\Domain\Entity\Mother\InvitationMother;
use Erpify\Tests\Unit\Iam\Invitation\Infrastructure\Cli\CapturingInvitationEmailSender;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * A fresh link for a pending invitation, which kills the one before it. Nothing here can read an account, so the answer
 * is the same whoever has the address by now.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
#[CoversClass(ResendInvitation::class)]
#[CoversClass(ResendableInvitationNotFound::class)]
final class ResendInvitationTest extends TestCase
{
    private const string NOW = '2026-07-13T10:00:00+00:00';

    private SpyInvitationEmailSender $emailSender;

    private RecordingEventBus $eventBus;

    private TransactionObservingAuditLogger $audit;

    private CountingTransactionManager $transactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->transactions = new CountingTransactionManager();
        $this->audit = new TransactionObservingAuditLogger($this->transactions);
        SystemClock::set(FixedClock::at(self::NOW));
        $this->emailSender = new SpyInvitationEmailSender();
        $this->eventBus = new RecordingEventBus();
    }

    #[Test]
    #[DataProvider('provideEitherWayInCases')]
    public function itReplacesTheLinkAndMailsTheNewOneToTheAddressOfTheInvitation(string $entry): void
    {
        [$invitation, $oldToken] = InvitationMother::pendingWithToken();
        $invitations = new InMemoryInvitationRepository($invitation);

        $issued = $this->resend($invitations, $entry, $invitation);

        $this->assertSame(InvitationStatus::SENT, $invitation->status());
        $this->assertFalse($this->opens($invitation, $oldToken));
        $this->assertTrue($this->opens($invitation, $issued->acceptToken));
        // The accept selects the row by the invitation's own id, so a token built on the row's would open nothing.
        $this->assertStringStartsWith(InvitationMother::DEFAULT_ID . '.', $issued->acceptToken);
        $this->assertTrue($issued->mailerAccepted);
        $this->assertSame(
            [['recipient' => InvitationMother::DEFAULT_ADDRESS, 'token' => $issued->acceptToken]],
            $this->emailSender->sent,
        );
        $this->assertSame([], $invitations->unlockedReads);
        $this->assertCount(1, $this->eventBus->publishedEvents);
        $this->assertInstanceOf(InvitationResent::class, $this->eventBus->publishedEvents[0]);
    }

    #[Test]
    #[DataProvider('provideEitherWayInCases')]
    public function whoSentItAgainIsOneSecurityRowOverTheInvitation(string $entry): void
    {
        $invitation = InvitationMother::pending();

        $this->resend(new InMemoryInvitationRepository($invitation), $entry, $invitation);

        $this->assertCount(1, $this->audit->records);
        $record = $this->audit->records[0];
        $this->assertSame('INVITATION_RESENT', $record['action']);
        $this->assertSame(AuditLevel::SECURITY, $record['level']);
        $this->assertSame('Invitation', $record['resource']?->type);
        $this->assertSame(InvitationMother::DEFAULT_ID, $record['resource']->id);
        $this->assertSame([], $record['metadata']);
        $this->assertTrue($record['inTransaction']);
    }

    #[Test]
    #[DataProvider('provideEitherWayInCases')]
    public function anotherOrganizationsIsNotFoundAndItsLinkGoesOnWorking(string $entry): void
    {
        [$invitation, $token] = InvitationMother::pendingWithToken(
            organizationId: FixedTenantContext::OTHER_ORGANIZATION_ID,
        );

        try {
            $this->resend(new InMemoryInvitationRepository($invitation), $entry, $invitation);
            $this->fail($entry . " reached another organization's invitation");
        } catch (InvitationNotFound|ResendableInvitationNotFound) {
            $this->assertNothingWasSent();
            $this->assertTrue($this->opens($invitation, $token));
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideEitherWayInCases(): iterable
    {
        yield 'by its own id' => ['resend'];
        yield 'by the row the register shows' => ['resendForInvitedUser'];
    }

    /** The send runs after the commit, so the link before is dead either way and the caller has to be told. */
    #[Test]
    public function itReportsARefusedSendWithoutLosingTheCommittedReissue(): void
    {
        [$invitation, $oldToken] = InvitationMother::pendingWithToken();

        $issued = $this->useCase(
            new InMemoryInvitationRepository($invitation),
            CapturingInvitationEmailSender::refusing(),
        )->resend(InvitationMother::DEFAULT_ID);

        $this->assertFalse($issued->mailerAccepted);
        $this->assertFalse($this->opens($invitation, $oldToken));
    }

    #[Test]
    public function somebodyWhoAcceptedHasNothingPending(): void
    {
        $personId = Uuid::generate();

        try {
            $this->useCase(new InMemoryInvitationRepository(InvitationMother::acceptedBy($personId)))
                ->resendForInvitedUser($personId)
            ;
            $this->fail('Expected ResendableInvitationNotFound.');
        } catch (ResendableInvitationNotFound $resendableInvitationNotFound) {
            $this->assertSame('resendable-invitation-not-found', $resendableInvitationNotFound->type());
            $this->assertSame(['userId' => $personId], $resendableInvitationNotFound->context());
        }

        $this->assertNothingWasSent();
    }

    private function assertNothingWasSent(): void
    {
        $this->assertSame([], $this->emailSender->sent);
        $this->assertSame([], $this->eventBus->publishedEvents);
        $this->assertSame([], $this->audit->records);
    }

    private function resend(
        InMemoryInvitationRepository $invitations,
        string $entry,
        Invitation $invitation,
    ): IssuedInvitation {
        $useCase = $this->useCase($invitations);

        return match ($entry) {
            'resend' => $useCase->resend((string) $invitation->getId()),
            default => $useCase->resendForInvitedUser($invitation->invitedUserId()),
        };
    }

    private function useCase(
        InMemoryInvitationRepository $invitations,
        ?InvitationEmailSender $emailSender = null,
    ): ResendInvitation {
        return new ResendInvitation(
            $invitations,
            new SendInvitationEmailBestEffort($emailSender ?? $this->emailSender, new NullLogger()),
            $this->eventBus,
            $this->transactions,
            new FixedClock(new DateTimeImmutable(self::NOW)),
            new RecordInvitationAudit($this->audit),
            new FixedTenantContext(),
        );
    }

    private function opens(Invitation $invitation, string $token): bool
    {
        return $invitation->verify(
            \substr($token, (int) \strpos($token, '.') + 1),
            new DateTimeImmutable(self::NOW),
        );
    }
}
