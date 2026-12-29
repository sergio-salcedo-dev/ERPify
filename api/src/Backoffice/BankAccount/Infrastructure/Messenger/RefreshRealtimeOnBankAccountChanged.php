<?php

declare(strict_types=1);

namespace Erpify\Backoffice\BankAccount\Infrastructure\Messenger;

use Erpify\Backoffice\BankAccount\Domain\Event\BankAccountCreatedDomainEvent;
use Erpify\Backoffice\BankAccount\Domain\Event\BankAccountDeletedDomainEvent;
use Erpify\Backoffice\BankAccount\Domain\Event\BankAccountStatusChangedDomainEvent;
use Erpify\Backoffice\BankAccount\Domain\Event\BankAccountUpdatedDomainEvent;
use Erpify\Backoffice\BankAccount\Domain\MercureBankAccountTopic;
use Erpify\Shared\Event\Domain\OrganizationDomainEvent;
use Erpify\Shared\Realtime\Application\RealtimePublisher;
use Erpify\Shared\Tenancy\Infrastructure\Messenger\TenantBound;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Publishes bank-account lifecycle events to the Mercure hub on private topics so other connected
 * back-office clients refetch their list/detail views in real time.
 *
 * The broadcast is deliberately minimal and PII-free — `{type, id, bankId}` only, never the IBAN /
 * holder name / BIC / alias. The PWA reacts by refetching through the authenticable read; it never
 * consumes account data from the payload. Duplicate-safe: at-least-once delivery may re-publish an
 * Update, but clients reconcile by refetching (a replay is a no-op once in sync), so this handler is
 * intentionally not deduplicated.
 */
#[TenantBound]
final readonly class RefreshRealtimeOnBankAccountChanged
{
    public function __construct(
        private RealtimePublisher $publisher,
    ) {
    }

    #[AsMessageHandler]
    public function onBankAccountCreated(BankAccountCreatedDomainEvent $event): void
    {
        $this->publish('bank_account.created', $event, $event->bankId());
    }

    #[AsMessageHandler]
    public function onBankAccountUpdated(BankAccountUpdatedDomainEvent $event): void
    {
        $this->publish('bank_account.updated', $event, $event->bankId());
    }

    #[AsMessageHandler]
    public function onBankAccountDeleted(BankAccountDeletedDomainEvent $event): void
    {
        $this->publish('bank_account.deleted', $event, $event->bankId());
    }

    /**
     * A lifecycle transition signals the same "refetch" to the UI as a descriptive edit, so it reuses
     * the `bank_account.updated` realtime type — the precise from/to fact lives in the event store, not
     * the broadcast.
     */
    #[AsMessageHandler]
    public function onBankAccountStatusChanged(BankAccountStatusChangedDomainEvent $event): void
    {
        $this->publish('bank_account.updated', $event, $event->bankId());
    }

    private function publish(string $type, OrganizationDomainEvent $event, string $bankId): void
    {
        $accountId = $event->aggregateId();

        $this->publisher->publish(
            $event->organizationId(),
            [
                MercureBankAccountTopic::collection(),
                MercureBankAccountTopic::forBank($bankId),
                MercureBankAccountTopic::forAccount($accountId),
            ],
            ['type' => $type, 'id' => $accountId, 'bankId' => $bankId],
        );
    }
}
