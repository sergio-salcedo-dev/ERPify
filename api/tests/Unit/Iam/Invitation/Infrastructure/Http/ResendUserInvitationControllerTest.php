<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Invitation\Infrastructure\Http;

use Erpify\Iam\Invitation\Application\InvitationEmailSender;
use Erpify\Iam\Invitation\Application\ResendInvitation;
use Erpify\Iam\Invitation\Domain\Entity\Invitation;
use Erpify\Iam\Invitation\Domain\Exception\InvitationEmailNotSent;
use Erpify\Iam\Invitation\Infrastructure\Http\ResendUserInvitationController;
use Erpify\Iam\Invitation\Infrastructure\Security\InvitationResendThrottle;
use Erpify\Shared\Audit\Domain\ActorContext;
use Erpify\Shared\Clock\Domain\SystemClock;
use Erpify\Shared\ErrorContract\Domain\Exception\RateLimitExceeded;
use Erpify\Shared\Uuid\Domain\InvalidUuidException;
use Erpify\Tests\Double\Clock\FixedClock;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Unit\Iam\Invitation\Application\InMemoryInvitationRepository;
use Erpify\Tests\Unit\Iam\Invitation\Application\InvitationActs;
use Erpify\Tests\Unit\Iam\Invitation\Domain\Entity\Mother\InvitationMother;
use Erpify\Tests\Unit\Iam\Invitation\Infrastructure\Cli\CapturingInvitationEmailSender;
use Erpify\Tests\Unit\Shared\Audit\Infrastructure\Double\FixedActorContextFactory;
use Erpify\Tests\Unit\Shared\Audit\Infrastructure\Double\RecordingAuditLogger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

/**
 * Drives the resend controller over the real {@see ResendInvitation} on in-memory repositories, because the
 * two properties worth pinning live on the wire: the accept token — a credential — never reaches the response,
 * and a send the mailer refused is reported instead of answered with a success the invitee cannot use. The
 * second path is unreachable from the acceptance lane, whose mailer never fails.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
#[CoversClass(ResendUserInvitationController::class)]
#[CoversClass(InvitationEmailNotSent::class)]
final class ResendUserInvitationControllerTest extends TestCase
{
    private const string NOW = '2026-07-17T10:00:00+00:00';

    private const string ADMIN_ID = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a66';

    private RecordingAuditLogger $auditLogger;

    private Invitation $invitation;

    protected function setUp(): void
    {
        parent::setUp();
        SystemClock::set(FixedClock::at(self::NOW));
        $this->auditLogger = new RecordingAuditLogger();
        $this->invitation = InvitationMother::pending();
    }

    #[Test]
    public function itResendsAndAnswersABodylessNoContentThatCarriesNoToken(): void
    {
        $emailSender = CapturingInvitationEmailSender::accepting();

        $response = $this->controller($emailSender)($this->invitation->invitedUserId());

        $this->assertSame(Response::HTTP_NO_CONTENT, $response->getStatusCode(), (string) $response->getContent());
        $this->assertSame('', (string) $response->getContent());
        // The send happened, and with a token the response could have echoed — which is what makes the empty
        // body an assertion rather than an accident of a flow that minted nothing.
        $this->assertStringStartsWith(InvitationMother::DEFAULT_ID . '.', $emailSender->capturedToken());
    }

    #[Test]
    public function itReportsARefusedSendAsServiceUnavailableWithoutTheToken(): void
    {
        $emailSender = CapturingInvitationEmailSender::refusing();

        try {
            $this->controller($emailSender)($this->invitation->invitedUserId());
            $this->fail('Expected InvitationEmailNotSent.');
        } catch (InvitationEmailNotSent $invitationEmailNotSent) {
            $this->assertSame('invitation-email-not-sent', $invitationEmailNotSent->type());
            // The CLI hands the token over when the mail fails; the wire never may, and the problem goes to the
            // error tracker, so it carries neither the token nor the person it was minted for.
            $this->assertSame([], $invitationEmailNotSent->context());
            $this->assertStringNotContainsString($emailSender->capturedSecret(), $invitationEmailNotSent->title());
        }
    }

    #[Test]
    public function aSpentBudgetRefusesBeforeTheLinkIsTouched(): void
    {
        $emailSender = CapturingInvitationEmailSender::accepting();
        $controller = $this->controller($emailSender, budget: 1);
        $controller($this->invitation->invitedUserId());
        $deliveredToken = $emailSender->capturedToken();

        try {
            $controller($this->invitation->invitedUserId());
            $this->fail('A spent per-invitee budget must refuse out loud.');
        } catch (RateLimitExceeded) {
            // Asserted below: the budget protects the link the invitee holds, so a refusal reaches no row.
        }

        // The link mailed by the admitted call is still the last one sent, and only that call left a row.
        $this->assertSame($deliveredToken, $emailSender->capturedToken());
        $this->assertCount(1, $this->auditLogger->records);
    }

    #[Test]
    public function aMalformedIdIsRefusedWithoutSpendingTheInviteesBudget(): void
    {
        $controller = $this->controller(CapturingInvitationEmailSender::accepting(), budget: 1);

        try {
            $controller(' ' . $this->invitation->invitedUserId());
            $this->fail('A padded id must be refused as a malformed UUID.');
        } catch (InvalidUuidException) {
            // Asserted below: the refusal must leave the real person's single slot untouched.
        }

        $response = $controller($this->invitation->invitedUserId());
        $this->assertSame(Response::HTTP_NO_CONTENT, $response->getStatusCode(), (string) $response->getContent());
    }

    private function controller(InvitationEmailSender $emailSender, int $budget = 5): ResendUserInvitationController
    {
        return new ResendUserInvitationController(InvitationActs::resend(
            new InMemoryInvitationRepository($this->invitation),
            $emailSender,
            $this->auditLogger,
        ), new InvitationResendThrottle(
            new RateLimiterFactory(
                ['id' => 'per_invitee', 'policy' => 'sliding_window', 'limit' => $budget, 'interval' => '1 day'],
                new InMemoryStorage(),
            ),
            new RateLimiterFactory(
                ['id' => 'per_actor_invitee', 'policy' => 'sliding_window', 'limit' => 100, 'interval' => '1 day'],
                new InMemoryStorage(),
            ),
            new RequestStack(),
            new FixedActorContextFactory(ActorContext::forUser(self::ADMIN_ID)),
            new FixedTenantContext(),
            new InMemoryInvitationRepository($this->invitation),
            'test-kernel-secret',
        ));
    }
}
