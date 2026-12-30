<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Invitation\Domain\Entity;

use DateTimeImmutable;
use Erpify\Iam\Invitation\Domain\Entity\Invitation;
use Erpify\Iam\Invitation\Domain\Enum\InvitationStatus;
use Erpify\Iam\Invitation\Domain\Event\InvitationAccepted;
use Erpify\Iam\Invitation\Domain\Event\InvitationCreated;
use Erpify\Iam\Invitation\Domain\Event\InvitationResent;
use Erpify\Iam\Invitation\Domain\Event\InvitationRevoked;
use Erpify\Iam\Invitation\Domain\Event\InvitationSent;
use Erpify\Iam\Invitation\Domain\Exception\InvalidInvitationTransition;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Token\Domain\GeneratedToken;
use Erpify\Shared\Token\Domain\SingleUseToken;
use Erpify\Shared\Uuid\Domain\InvalidUuidException;
use Erpify\Shared\Uuid\Domain\Uuid;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * The invitation lifecycle machine: `CREATED → SENT → ACCEPTED|REVOKED|EXPIRED`, each transition guarded and
 * event-recording; illegal transitions raise {@see InvalidInvitationTransition}. {@see Invitation::verify()} is
 * opaque — a wrong secret and a lapsed TTL both fail as false.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") one event per transition
 */
#[CoversClass(Invitation::class)]
final class InvitationTest extends TestCase
{
    private const string INVITATION_ID = '0190b1c2-d3e4-7f5a-8b6c-1d2e3f4a5c00';

    private const string PERSON_ID = '0190b1c2-d3e4-7f5a-8b6c-1d2e3f4a5c01';

    private const string ADDRESS = 'invitee@erpify.test';

    private const string ORG_ID = '0190b1c2-d3e4-7f5a-8b6c-1d2e3f4a5c02';

    private const string NOW = '2026-07-13T10:00:00+00:00';

    #[Test]
    public function itIsMintedInCreatedRecordingInvitationCreated(): void
    {
        $invitation = $this->create();

        $this->assertSame(InvitationStatus::CREATED, $invitation->status());
        $this->assertSame(self::ORG_ID, $invitation->organizationId());
        $this->assertSame(self::ADDRESS, $invitation->address());
        $this->assertSame([Role::EDITOR, Role::VIEWER], $invitation->roles(), 'each once, in a stable order');
        $this->assertTrue(Uuid::isValid($invitation->invitedUserId()));
        $this->assertNotSame($invitation->invitedUserId(), $this->create()->invitedUserId(), 'an id of its own');

        $events = $invitation->pullDomainEvents();
        $this->assertCount(1, $events);
        $this->assertInstanceOf(InvitationCreated::class, $events[0]);
        $this->assertSame($invitation->invitedUserId(), $events[0]->invitedUserId());
    }

    #[Test]
    public function itIsSentFromCreatedRecordingInvitationSent(): void
    {
        $invitation = $this->create();
        $invitation->pullDomainEvents();

        $invitation->markSent();

        $this->assertSame(InvitationStatus::SENT, $invitation->status());
        $this->assertRecordedExactly($invitation, InvitationSent::class);
    }

    #[Test]
    public function itIsAcceptedFromSentAndNamesThePersonFromThenOn(): void
    {
        $invitation = $this->sent();

        $invitation->accept(self::PERSON_ID);

        $this->assertSame(InvitationStatus::ACCEPTED, $invitation->status());
        $this->assertSame(self::PERSON_ID, $invitation->invitedUserId());
        $events = $invitation->pullDomainEvents();
        $this->assertCount(1, $events);
        $this->assertInstanceOf(InvitationAccepted::class, $events[0]);
        $this->assertSame(self::PERSON_ID, $events[0]->invitedUserId());
        $this->assertKeepsNothingOfTheInvitee($invitation);
    }

    #[Test]
    public function itIsNotAcceptedForAnIdThatIsNoUuid(): void
    {
        $invitation = $this->sent();

        try {
            $invitation->accept('not-a-uuid');
            $this->fail('Expected InvalidUuidException.');
        } catch (Throwable $throwable) {
            $this->assertInstanceOf(InvalidUuidException::class, $throwable);
            $this->assertSame(InvitationStatus::SENT, $invitation->status());
            $this->assertSame(self::ADDRESS, $invitation->address());
        }
    }

    #[Test]
    public function itIsRevokedFromSentRecordingInvitationRevoked(): void
    {
        $invitation = $this->sent();

        $invitation->revoke();

        $this->assertSame(InvitationStatus::REVOKED, $invitation->status());
        $this->assertRecordedExactly($invitation, InvitationRevoked::class);
        $this->assertKeepsNothingOfTheInvitee($invitation);
    }

    #[Test]
    public function itIsResentWithAFreshTokenStayingSentAndInvalidatingTheOld(): void
    {
        $old = SingleUseToken::mint($this->future());
        $invitation = Invitation::create(self::INVITATION_ID, self::ORG_ID, self::ADDRESS, $old->token);
        $invitation->markSent();
        $invitation->pullDomainEvents();

        $fresh = SingleUseToken::mint($this->future());
        $invitation->resend($fresh->token);

        $this->assertSame(InvitationStatus::SENT, $invitation->status());
        $this->assertFalse($invitation->verify($old->plaintext(), $this->now()));
        $this->assertTrue($invitation->verify($fresh->plaintext(), $this->now()));
        $this->assertRecordedExactly($invitation, InvitationResent::class);
    }

    #[Test]
    public function itRejectsIllegalTransitions(): void
    {
        $this->assertRejects($this->create(), static function (Invitation $i): void {
            $i->accept(self::PERSON_ID);
        });
        $this->assertRejects($this->sent(), static function (Invitation $i): void {
            $i->markSent();
        });
        $this->assertRejects($this->accepted(), static function (Invitation $i): void {
            $i->revoke();
        });
    }

    #[Test]
    public function verifyIsOpaqueToAWrongSecretAndAnExpiredTtl(): void
    {
        $valid = SingleUseToken::mint($this->future());
        $invitation = Invitation::create(self::INVITATION_ID, self::ORG_ID, self::ADDRESS, $valid->token);

        $this->assertTrue($invitation->verify($valid->plaintext(), $this->now()));
        $this->assertFalse($invitation->verify('the-wrong-secret', $this->now()));

        $expiredToken = SingleUseToken::mint($this->past());
        $expiredInvitation = Invitation::create(self::INVITATION_ID, self::ORG_ID, self::ADDRESS, $expiredToken->token);
        $this->assertFalse($expiredInvitation->verify($expiredToken->plaintext(), $this->now()));
    }

    /**
     * @param callable(Invitation): void $illegalTransition
     */
    private function assertRejects(Invitation $invitation, callable $illegalTransition): void
    {
        try {
            $illegalTransition($invitation);
            $this->fail('Expected InvalidInvitationTransition.');
        } catch (InvalidInvitationTransition $invalidInvitationTransition) {
            $this->assertSame('invalid-invitation-transition', $invalidInvitationTransition->type());
        }
    }

    /**
     * @param class-string $eventClass
     */
    private function assertRecordedExactly(Invitation $invitation, string $eventClass): void
    {
        $events = $invitation->pullDomainEvents();
        $this->assertCount(1, $events);
        $this->assertInstanceOf($eventClass, $events[0]);
    }

    /** They are the personal data of somebody who may never have heard of the organization. */
    private function assertKeepsNothingOfTheInvitee(Invitation $invitation): void
    {
        foreach ([$invitation->address(...), $invitation->roles(...)] as $read) {
            $refused = false;

            try {
                $read();
            } catch (LogicException) {
                $refused = true;
            }

            $this->assertTrue($refused, 'an invitation that ended still says whom it was for');
        }
    }

    private function accepted(): Invitation
    {
        $invitation = $this->sent();
        $invitation->accept(self::PERSON_ID);
        $invitation->pullDomainEvents();

        return $invitation;
    }

    private function create(): Invitation
    {
        return Invitation::create(
            self::INVITATION_ID,
            self::ORG_ID,
            self::ADDRESS,
            $this->mint()->token,
            Role::VIEWER,
            Role::EDITOR,
            Role::VIEWER,
        );
    }

    private function sent(): Invitation
    {
        $invitation = $this->create();
        $invitation->markSent();
        $invitation->pullDomainEvents();

        return $invitation;
    }

    private function mint(): GeneratedToken
    {
        return SingleUseToken::mint($this->future());
    }

    private function now(): DateTimeImmutable
    {
        return new DateTimeImmutable(self::NOW);
    }

    private function future(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-07-16T10:00:00+00:00');
    }

    private function past(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-07-10T10:00:00+00:00');
    }
}
