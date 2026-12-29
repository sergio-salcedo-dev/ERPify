<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

use Erpify\Organization\Membership\Application\FindUserOrganizationId;
use Erpify\Shared\Audit\Application\AuditLogger;
use Erpify\Shared\Audit\Domain\AuditLevel;
use Erpify\Shared\Audit\Domain\AuditResource;
use Erpify\Shared\Tenancy\Application\OrganizationScope;

/**
 * Writes a `security` row about one identity in the trail of the organization that identity belongs to.
 *
 * The rows of a sign-in, a recovery or a sweep are written while nobody is signed in, and those an administrator
 * causes are written in the administrator's session. In both the row is about a person, so the organization is that
 * person's, read from their membership, and never the one of whoever's request or tick this is. A person in no
 * organization, or in several, names none: the row then takes whatever the unit of work acts for, which on a public
 * route, in a sweep and in the console without an organization is nobody.
 *
 * It names no action of its own, and it fails as the logger does: whether a failed row may cost the act is each
 * caller's decision. The lookup costs one statement, so on a route that answers alike for every address the caller
 * writes after the response.
 */
final readonly class RecordIdentityAudit
{
    public function __construct(
        private AuditLogger $auditLogger,
        private FindUserOrganizationId $organizations,
        private OrganizationScope $scope,
    ) {
    }

    /**
     * @param array<string, mixed> $metadata
     */
    public function record(string $action, string $userId, array $metadata = []): void
    {
        $write = function () use ($action, $userId, $metadata): void {
            $this->auditLogger->log(
                $action,
                AuditLevel::SECURITY,
                AuditResource::of(FulfilIdentityErasure::SUBJECT_RESOURCE_TYPE, $userId),
                $metadata,
            );
        };

        $organizationId = $this->organizations->soleOf($userId);

        if (null === $organizationId) {
            $write();

            return;
        }

        $this->scope->within($organizationId, $write);
    }

    /** The same kind of row when the act resolved to no identity: it names nobody, so it is in nobody's trail. */
    public function recordOfNobody(string $action): void
    {
        $this->auditLogger->log($action, AuditLevel::SECURITY);
    }
}
