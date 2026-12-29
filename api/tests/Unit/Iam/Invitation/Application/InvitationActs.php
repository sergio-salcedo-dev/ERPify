<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Invitation\Application;

use Erpify\Iam\Identity\Application\AdministrationLock;
use Erpify\Iam\Invitation\Application\InvitationEmailSender;
use Erpify\Iam\Invitation\Application\RecordInvitationAudit;
use Erpify\Iam\Invitation\Application\ResendInvitation;
use Erpify\Iam\Invitation\Application\SendInvitation;
use Erpify\Iam\Invitation\Application\SendInvitationEmailBestEffort;
use Erpify\Shared\Audit\Application\AuditLogger;
use Erpify\Shared\Audit\Domain\ActorContext;
use Erpify\Shared\Clock\Domain\SystemClock;
use Erpify\Shared\Validation\Application\Validator;
use Erpify\Tests\Double\Clock\FixedClock;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Unit\Iam\Identity\Application\InMemoryActiveAdministratorDirectory;
use Erpify\Tests\Unit\Iam\Identity\Application\ListedOrganizationPeople;
use Erpify\Tests\Unit\Iam\Identity\Application\RecordingIdentityAddressLock;
use Erpify\Tests\Unit\Shared\Audit\Infrastructure\Double\FixedActorContextFactory;
use Erpify\Tests\Unit\Shared\Audit\Infrastructure\Double\RecordingAuditLogger;
use Psr\Log\NullLogger;
use Symfony\Component\Validator\Validation;

/**
 * The real use cases over in-memory stores, for whoever tests an adapter in front of them.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
final readonly class InvitationActs
{
    public static function send(
        InMemoryInvitationRepository $invitations,
        InvitationEmailSender $emailSender,
    ): SendInvitation {
        return new SendInvitation(
            new ListedOrganizationPeople(),
            new RecordingIdentityAddressLock(),
            $invitations,
            new SendInvitationEmailBestEffort($emailSender, new NullLogger()),
            new RecordingEventBus(),
            new InlineTransactionManager(),
            new FixedClock(SystemClock::now()),
            new FixedTenantContext(),
            new AdministrationLock(
                new InMemoryActiveAdministratorDirectory([]),
                new FixedActorContextFactory(ActorContext::system()),
            ),
            new Validator(Validation::createValidator()),
            new RecordInvitationAudit(new RecordingAuditLogger()),
        );
    }

    public static function resend(
        InMemoryInvitationRepository $invitations,
        InvitationEmailSender $emailSender,
        ?AuditLogger $audit = null,
    ): ResendInvitation {
        return new ResendInvitation(
            $invitations,
            new SendInvitationEmailBestEffort($emailSender, new NullLogger()),
            new RecordingEventBus(),
            new InlineTransactionManager(),
            new FixedClock(SystemClock::now()),
            new RecordInvitationAudit($audit ?? new RecordingAuditLogger()),
            new FixedTenantContext(),
        );
    }
}
