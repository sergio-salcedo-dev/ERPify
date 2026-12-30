<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Application;

use Erpify\Iam\Identity\Application\RecordIdentityAudit;
use Erpify\Organization\Membership\Application\FindMembershipStanding;
use Erpify\Shared\Audit\Application\AuditLogger;
use Erpify\Tests\Double\Tenancy\RecordingOrganizationScope;
use Erpify\Tests\Unit\Organization\Membership\Application\InMemoryMembershipRepository;

/** The recorder of rows about a person over a double of the logger, for a subject who is in no organization unless told. */
final class IdentityAudits
{
    public static function to(
        AuditLogger $auditLogger,
        InMemoryMembershipRepository $memberships = new InMemoryMembershipRepository(),
    ): RecordIdentityAudit {
        return new RecordIdentityAudit(
            $auditLogger,
            new FindMembershipStanding($memberships),
            new RecordingOrganizationScope(),
        );
    }
}
