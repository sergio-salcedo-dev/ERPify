<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Backoffice\Bank\Infrastructure\Messenger;

use Erpify\Shared\Mailer\Application\NotificationRecipient;
use Erpify\Shared\Mailer\Application\OrganizationAdministratorMailboxes;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Override;

/**
 * The administrators of each organization, by its id.
 */
final readonly class InMemoryAdministratorMailboxes implements OrganizationAdministratorMailboxes
{
    /** The one organization that has administrators. */
    public const string ORGANIZATION_ID = FixedTenantContext::ORGANIZATION_ID;

    /**
     * @param array<string, list<string>> $mailboxes
     */
    private function __construct(private array $mailboxes)
    {
    }

    /** Mailboxes of the organization the mothers' events name, beside one of another that must never be reached. */
    public static function holding(string ...$mailboxes): self
    {
        return new self([
            self::ORGANIZATION_ID => \array_values($mailboxes),
            FixedTenantContext::OTHER_ORGANIZATION_ID => ['stranger@erpify.test'],
        ]);
    }

    #[Override]
    public function of(string $organizationId): array
    {
        return \array_map(
            static fn (string $email): NotificationRecipient => new NotificationRecipient('user-of-' . $email, $email),
            $this->mailboxes[$organizationId] ?? [],
        );
    }
}
