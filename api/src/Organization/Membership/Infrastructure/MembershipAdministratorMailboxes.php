<?php

declare(strict_types=1);

namespace Erpify\Organization\Membership\Infrastructure;

use Erpify\Iam\Identity\Application\Directory\IdentitySummaries;
use Erpify\Organization\Membership\Domain\Entity\Membership;
use Erpify\Organization\Membership\Domain\Repository\MembershipRepository;
use Erpify\Shared\Mailer\Application\NotificationRecipient;
use Erpify\Shared\Mailer\Application\OrganizationAdministratorMailboxes;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * The organization's own memberships, asked of the identity context a page at a time for who is an active
 * administrator among them.
 */
#[AsAlias(OrganizationAdministratorMailboxes::class)]
final readonly class MembershipAdministratorMailboxes implements OrganizationAdministratorMailboxes
{
    private const int PAGE = 100;

    private const string ACTIVE = 'ACTIVE';

    private const string ADMINISTRATOR = 'ADMIN';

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
        $userIds = \array_map(
            static fn (Membership $membership): string => $membership->userId(),
            $this->memberships->findByOrganizationId($organizationId),
        );

        $recipients = [];

        foreach (\array_chunk($userIds, self::PAGE) as $page) {
            foreach ($this->identities->forIds($page) as $identity) {
                if (self::ACTIVE === $identity->status && \in_array(self::ADMINISTRATOR, $identity->roles, true)) {
                    $recipients[] = new NotificationRecipient($identity->userId, $identity->email);
                }
            }
        }

        return $recipients;
    }
}
