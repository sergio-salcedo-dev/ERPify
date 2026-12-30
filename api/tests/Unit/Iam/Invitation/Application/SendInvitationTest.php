<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Invitation\Application;

use DateTimeImmutable;
use Erpify\Iam\Identity\Application\AdministrationLock;
use Erpify\Iam\Identity\Domain\Exception\AdministrationNoLongerHeld;
use Erpify\Iam\Invitation\Application\IssuedInvitation;
use Erpify\Iam\Invitation\Application\RecordInvitationAudit;
use Erpify\Iam\Invitation\Application\SendInvitation;
use Erpify\Iam\Invitation\Application\WrittenInvitation;
use Erpify\Iam\Invitation\Domain\Enum\InvitationStatus;
use Erpify\Iam\Invitation\Domain\Event\InvitationCreated;
use Erpify\Iam\Invitation\Domain\Event\InvitationSent;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Audit\Domain\ActorContext;
use Erpify\Shared\Clock\Domain\SystemClock;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Shared\Validation\Application\Validator;
use Erpify\Tests\Double\Clock\FixedClock;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Unit\Iam\Identity\Application\InMemoryActiveAdministratorDirectory;
use Erpify\Tests\Unit\Iam\Identity\Application\ListedOrganizationPeople;
use Erpify\Tests\Unit\Iam\Identity\Application\RecordingIdentityAddressLock;
use Erpify\Tests\Unit\Shared\Audit\Infrastructure\Double\FixedActorContextFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Component\Validator\Validation;

/**
 * Driven with the real collaborators over in-memory stores. That no account is read is its constructor: it is given
 * nothing that could answer the question.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
#[CoversClass(WrittenInvitation::class)]
#[CoversClass(SendInvitation::class)]
#[CoversClass(RecordInvitationAudit::class)]
final class SendInvitationTest extends TestCase
{
    private const string NOW = '2026-07-13T10:00:00+00:00';

    private const string ADDRESS = 'newbie@erpify.test';

    private InMemoryInvitationRepository $invitations;

    private SpyInvitationEmailSender $emailSender;

    private RecordingEventBus $eventBus;

    private TransactionObservingAuditLogger $audit;

    private CountingTransactionManager $transactions;

    private RecordingIdentityAddressLock $addressLock;

    protected function setUp(): void
    {
        parent::setUp();
        $this->transactions = new CountingTransactionManager();
        $this->audit = new TransactionObservingAuditLogger($this->transactions);
        SystemClock::set(FixedClock::at(self::NOW));
        $this->invitations = new InMemoryInvitationRepository();
        $this->emailSender = new SpyInvitationEmailSender();
        $this->eventBus = new RecordingEventBus();
        $this->addressLock = new RecordingIdentityAddressLock();
    }

    #[Test]
    public function itKeepsTheAddressAndTheRolesInTheInvitationAndMailsTheToken(): void
    {
        $issued = $this->sender()->invite(' Newbie@Erpify.Test ', Role::EDITOR);

        $this->assertSame([self::ADDRESS], $this->addressLock->held);
        $this->assertCount(1, $this->invitations->saved);
        $invitation = $this->invitations->saved[0];
        $this->assertSame(InvitationStatus::SENT, $invitation->status());
        $this->assertSame(self::ADDRESS, $invitation->address());
        $this->assertSame([Role::EDITOR], $invitation->roles());
        $this->assertSame(FixedTenantContext::ORGANIZATION_ID, $invitation->organizationId());

        $this->assertCount(2, $this->eventBus->publishedEvents);
        $this->assertInstanceOf(InvitationCreated::class, $this->eventBus->publishedEvents[0]);
        $this->assertInstanceOf(InvitationSent::class, $this->eventBus->publishedEvents[1]);

        $this->assertStringStartsWith($invitation->getId() . '.', $issued->acceptToken);
        $this->assertSame(
            [['recipient' => self::ADDRESS, 'token' => $issued->acceptToken]],
            $this->emailSender->sent,
        );
        $this->assertTrue($issued->mailerAccepted);
    }

    #[Test]
    public function theTrailSaysWhoWasInvitedByTheInvitationAndForWhat(): void
    {
        $this->sender()->invite(self::ADDRESS, Role::VIEWER, Role::ADMIN);

        $this->assertCount(1, $this->invitations->saved);
        $invitationId = $this->invitations->saved[0]->getId();
        $this->assertSame(
            ['INVITATION_CREATED', 'USER_ROLES_REQUESTED'],
            \array_column($this->audit->records, 'action'),
        );

        foreach ($this->audit->records as $record) {
            $this->assertSame('Invitation', $record['resource']?->type);
            $this->assertSame($invitationId, $record['resource']->id);
            $this->assertTrue($record['inTransaction']);
            $this->assertStringNotContainsString(self::ADDRESS, \json_encode($record['metadata'], JSON_THROW_ON_ERROR));
        }

        $this->assertSame(
            ['previous_roles' => [], 'new_roles' => ['ADMIN', 'VIEWER']],
            $this->audit->records[1]['metadata'] ?? null,
        );
    }

    #[Test]
    public function anAddressTheOrganizationAlreadyHasIsRefusedAndNothingIsWritten(): void
    {
        $this->assertRefusedOnTheAddress(
            'This email is already in use.',
            fn (): IssuedInvitation => $this->sender(new ListedOrganizationPeople(self::ADDRESS))
                ->invite('NEWBIE@erpify.test'),
        );
        $this->assertSame([self::ADDRESS], $this->addressLock->held, 'the question is asked holding the address');
    }

    #[Test]
    #[DataProvider('provideWhatIsNoAddressIsRefusedBeforeAnyLockCases')]
    public function whatIsNoAddressIsRefusedBeforeAnyLock(string $email): void
    {
        $this->assertRefusedOnTheAddress(
            null,
            fn (): IssuedInvitation => $this->sender()->invite($email, Role::VIEWER),
        );
        $this->assertSame([], $this->addressLock->held);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideWhatIsNoAddressIsRefusedBeforeAnyLockCases(): iterable
    {
        yield 'blank' => ['   '];
        yield 'no address' => ['not-an-email'];
        yield 'a line break in a quoted local part' => ["\"a\r\nb\"@erpify.test"];
        yield 'a NUL' => ["new\0bie@erpify.test"];
        yield 'a NUL before it' => ["\0newbie@erpify.test"];
        yield 'a NUL after it' => ["newbie@erpify.test\0"];
        yield 'longer than the column' => [\str_repeat('a', 250) . '@erpify.test'];
    }

    #[Test]
    public function anInvitationThatHandsOutAdminIsRefusedToSomebodyWhoStoppedAdministering(): void
    {
        $sender = $this->sender(actor: ActorContext::forUser(Uuid::generate()));

        try {
            $sender->invite(self::ADDRESS, Role::ADMIN);
            $this->fail('Expected AdministrationNoLongerHeld.');
        } catch (AdministrationNoLongerHeld) {
            $this->assertNothingWasWritten();
        }
    }

    #[Test]
    public function anInvitationWithoutAdminWaitsForNoAdministrator(): void
    {
        $this->sender(actor: ActorContext::forUser(Uuid::generate()))->invite(self::ADDRESS, Role::EDITOR);

        $this->assertCount(1, $this->invitations->saved);
    }

    /**
     * @param callable(): mixed $act
     */
    private function assertRefusedOnTheAddress(?string $message, callable $act): void
    {
        try {
            $act();
            $this->fail('Expected ValidationFailedException.');
        } catch (ValidationFailedException $validationFailedException) {
            $violation = $validationFailedException->getViolations()->get(0);
            $this->assertSame('email', $violation->getPropertyPath());

            if (null !== $message) {
                $this->assertSame($message, (string) $violation->getMessage());
            }
        }

        $this->assertNothingWasWritten();
    }

    private function assertNothingWasWritten(): void
    {
        $this->assertSame([], $this->invitations->saved);
        $this->assertSame([], $this->audit->records);
        $this->assertSame([], $this->eventBus->publishedEvents);
        $this->assertSame([], $this->emailSender->sent);
    }

    private function sender(
        ListedOrganizationPeople $people = new ListedOrganizationPeople(),
        ?ActorContext $actor = null,
    ): SendInvitation {
        return new SendInvitation(
            $people,
            $this->addressLock,
            $this->invitations,
            InvitationActs::mailing($this->emailSender),
            $this->eventBus,
            $this->transactions,
            new FixedClock(new DateTimeImmutable(self::NOW)),
            new FixedTenantContext(),
            new AdministrationLock(
                new InMemoryActiveAdministratorDirectory([]),
                new FixedActorContextFactory($actor ?? ActorContext::system()),
            ),
            new Validator(Validation::createValidator()),
            new RecordInvitationAudit($this->audit),
        );
    }
}
