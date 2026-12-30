<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

use Erpify\Organization\Membership\Application\FindMembershipStanding;
use Erpify\Shared\Audit\Application\AuditLogger;
use Erpify\Shared\Audit\Domain\AuditLevel;
use Erpify\Shared\Audit\Domain\AuditResource;
use Erpify\Shared\Tenancy\Application\OrganizationScope;

/**
 * Writes a `security` row about one identity in the trail of the organization the row concerns.
 *
 * A person who belongs to one organization is written about in its trail, whoever's request or tick this is. **For one
 * who belongs to several it is the organization in context, and nobody's when there is none**: an administrator acts on
 * them, and they act on their own account, in one of theirs; a sign-in, a recovery or a sweep names none, and a copy to
 * each would tell one what happened in another. A person of no organization is written about as one of several is.
 *
 * It names no action of its own, and it fails as the logger does: whether a failed row may cost the act is each
 * caller's decision. The lookup costs one statement, so on a route that answers alike for every address the caller
 * writes after the response.
 */
final readonly class RecordIdentityAudit
{
    public function __construct(
        private AuditLogger $auditLogger,
        private FindMembershipStanding $memberships,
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

        $organizations = \array_keys($this->memberships->allOf($userId));

        if (1 !== \count($organizations)) {
            $write();

            return;
        }

        $this->scope->within($organizations[0], $write);
    }

    /**
     * Whether the organization has the person now, for a row that is its own or nobody's. Ask it holding their identity
     * row, as whoever ends a membership does.
     */
    public function has(string $organizationId, string $userId): bool
    {
        return \array_key_exists(\strtolower($organizationId), $this->memberships->allOf($userId));
    }

    /**
     * The same kind of row when the act resolved to no identity: it names nobody, so it is in nobody's trail.
     *
     * @param array<string, mixed> $metadata
     */
    public function recordOfNobody(string $action, array $metadata = []): void
    {
        $this->auditLogger->log($action, AuditLevel::SECURITY, metadata: $metadata);
    }
}
