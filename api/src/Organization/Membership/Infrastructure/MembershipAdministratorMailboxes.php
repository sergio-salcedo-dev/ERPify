<?php

declare(strict_types=1);

namespace Erpify\Organization\Membership\Infrastructure;

use Erpify\Iam\Identity\Application\Directory\IdentitySummaries;
use Erpify\Organization\Membership\Domain\Repository\MembershipRepository;
use Erpify\Shared\Mailer\Application\NotificationRecipient;
use Erpify\Shared\Mailer\Application\OrganizationAdministratorMailboxes;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * The organization's own administrators, asked of the identity context a page at a time for where they are reached and
 * which of their accounts are active.
 */
#[AsAlias(OrganizationAdministratorMailboxes::class)]
final readonly class MembershipAdministratorMailboxes implements OrganizationAdministratorMailboxes
{
    private const int PAGE = 100;

    private const string ACTIVE = 'ACTIVE';

    public function __construct(
        private MembershipRepository $memberships,
        private IdentitySummaries $identities,
    ) {
    }

    /**
     * @return NotificationRecipient[]
     */
    #[Override]
    public function of(string $organizationId): array
    {
        $recipients = [];

        foreach (\array_chunk($this->memberships->administratorsOf($organizationId), self::PAGE) as $page) {
            foreach ($this->identities->forIds($page) as $identity) {
                if (self::ACTIVE === $identity->status) {
                    $recipients[] = new NotificationRecipient($identity->userId, $identity->email);
                }
            }
        }

        return $recipients;
    }
}
