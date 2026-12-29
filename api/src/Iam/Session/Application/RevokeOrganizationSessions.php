<?php

declare(strict_types=1);

namespace Erpify\Iam\Session\Application;

use Erpify\Iam\Session\Domain\Event\OrganizationSessionsRevoked;
use Erpify\Iam\Session\Domain\Repository\OrganizationSessions;
use Erpify\Shared\Clock\Domain\Clock;
use Erpify\Shared\Event\Domain\EventBus;
use Erpify\Shared\Persistence\Application\TransactionManager;
use Erpify\Shared\Tenancy\Application\TenantContext;
use Erpify\Shared\Tenancy\Application\TenantNotInContext;
use Erpify\Shared\Uuid\Domain\InvalidUuidException;
use Erpify\Shared\Uuid\Domain\Uuid;

/**
 * Ends every session a person holds in the organization in context, and touches none they hold elsewhere: what an
 * organization decides about its own member. {@see RevokeAllSessions} is for what concerns the account itself.
 *
 * The person is held first for the reason that one gives.
 */
final readonly class RevokeOrganizationSessions
{
    public function __construct(
        private OrganizationSessions $sessions,
        private EventBus $eventBus,
        private TransactionManager $transactionManager,
        private Clock $clock,
        private SessionSubjectLock $subjectLock,
        private TenantContext $tenant,
    ) {
    }

    /**
     * @throws InvalidUuidException when the id is not a well-formed UUID
     * @throws TenantNotInContext   when the unit of work acts for no organization
     */
    public function revoke(string $userId): void
    {
        Uuid::ensure($userId);
        $organizationId = $this->tenant->organizationId();

        $this->transactionManager->transactional(function () use ($userId, $organizationId): void {
            if (
                !$this->subjectLock->holdsLive($userId)
                || 0 === $this->sessions->revokeActiveIn($organizationId, $userId)
            ) {
                return;
            }

            $this->eventBus->publish(
                new OrganizationSessionsRevoked($userId, $organizationId, occurredOn: $this->clock->now()),
            );
        });
    }
}
