<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Application;

use Erpify\Iam\Identity\Application\AccountActPolicy;
use Erpify\Iam\Identity\Application\EraseSubjectByAddress;
use Erpify\Iam\Identity\Application\EraseSubjectInvitations;
use Erpify\Iam\Identity\Application\FulfilIdentityErasure;
use Erpify\Iam\Identity\Domain\Repository\UserRepository;
use Erpify\Iam\Invitation\Application\PurgeUserInvitations;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Unit\Iam\Invitation\Application\InMemoryInvitationRepository;
use Erpify\Tests\Unit\Shared\Audit\Infrastructure\Double\RecordingAuditLogger;

/**
 * The real {@see EraseSubjectInvitations} over in-memory stores, for whoever erases a person.
 *
 * @internal
 */
final readonly class SubjectInvitations
{
    public static function purgeOver(?InMemoryInvitationRepository $invitations = null): PurgeUserInvitations
    {
        return new PurgeUserInvitations($invitations ?? new InMemoryInvitationRepository(), new FixedTenantContext());
    }

    public static function erasureOver(
        UserRepository $users,
        ?InMemoryInvitationRepository $invitations = null,
        ?AccountActPolicy $accountActs = null,
        ?RecordingIdentityAddressLock $addressLock = null,
    ): EraseSubjectInvitations {
        return new EraseSubjectInvitations(
            $users,
            $addressLock ?? new RecordingIdentityAddressLock(),
            self::purgeOver($invitations),
            $accountActs ?? AccountActs::onAPersonOfNoOtherOrganization(),
        );
    }

    public static function byAddress(
        UserRepository $users,
        FulfilIdentityErasure $erasure,
        ?InMemoryInvitationRepository $invitations = null,
        ?RecordingIdentityAddressLock $addressLock = null,
    ): EraseSubjectByAddress {
        return new EraseSubjectByAddress(
            $users,
            $addressLock ?? new RecordingIdentityAddressLock(),
            $erasure,
            self::purgeOver($invitations),
            new InlineTransactionManager(),
            new RecordingAuditLogger(),
        );
    }
}
