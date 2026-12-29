<?php

declare(strict_types=1);

namespace Erpify\Backoffice\Bank\Infrastructure\Messenger;

use Erpify\Backoffice\Bank\Application\BankAccountCountEnricher;
use Erpify\Backoffice\Bank\Domain\Event\BankCreatedDomainEvent;
use Erpify\Backoffice\Bank\Domain\Event\BankDeletedDomainEvent;
use Erpify\Backoffice\Bank\Domain\Event\BankUpdatedDomainEvent;
use Erpify\Backoffice\Bank\Domain\MercureBankTopic;
use Erpify\Backoffice\Bank\Domain\Repository\BankLogoReader;
use Erpify\Shared\Realtime\Application\RealtimePublisher;
use Erpify\Shared\Tenancy\Application\OrganizationScope;
use Erpify\Shared\Tenancy\Infrastructure\Messenger\TenantBound;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Publishes bank lifecycle events to the open pages of the bank's organization, so their list and detail views
 * update in real time. The organization is the one the event names.
 *
 * Duplicate-safe: at-least-once delivery may re-publish an Update, but clients
 * reconcile by id (re-applying an update or a delete is a no-op once in sync).
 * Created/updated publish the public `toPrimitives()` shape; deleted publishes the
 * bank id alone.
 */
#[TenantBound]
final readonly class RefreshRealtimeOnBankChanged
{
    public function __construct(
        private RealtimePublisher $publisher,
        private OrganizationScope $organizationScope,
        private BankAccountCountEnricher $accountCountEnricher,
        private BankLogoReader $bankLogoReader,
    ) {
    }

    #[AsMessageHandler]
    public function onBankCreated(BankCreatedDomainEvent $event): void
    {
        $this->publisher->publish(
            $event->organizationId(),
            [MercureBankTopic::collection()],
            ['type' => 'bank.created', 'bank' => $this->bankPayload($event)],
        );
    }

    #[AsMessageHandler]
    public function onBankUpdated(BankUpdatedDomainEvent $event): void
    {
        $bankId = $event->aggregateId();

        $this->publisher->publish(
            $event->organizationId(),
            [MercureBankTopic::collection(), MercureBankTopic::forBank($bankId)],
            ['type' => 'bank.updated', 'bank' => $this->bankPayload($event)],
        );
    }

    #[AsMessageHandler]
    public function onBankDeleted(BankDeletedDomainEvent $event): void
    {
        $bankId = $event->aggregateId();

        $this->publisher->publish(
            $event->organizationId(),
            [MercureBankTopic::collection(), MercureBankTopic::forBank($bankId)],
            ['type' => 'bank.deleted', 'id' => $bankId],
        );
    }

    /**
     * Maps the event id and domain-event primitives to the PWA `BankPrimitives` shape. The id is the
     * aggregate id (envelope), not a payload field. Safe `??` access keeps the contract
     * resilient if the event payload ever changes; `accountCount` and `logoImageId` are resolved at publish time
     * so the PWA never receives `undefined`. The logo is not part of the event (a logo change records none), so it is
     * read from the row: a rename must carry the logo the bank holds now, because an open detail page replaces its
     * whole state with this payload and would otherwise blank it. A bank already gone resolves null. Both are read for
     * the event's organization, whoever the delivery acts for.
     *
     * @return array<string, string|int|null>
     */
    private function bankPayload(BankCreatedDomainEvent|BankUpdatedDomainEvent $event): array
    {
        $bankId = $event->aggregateId();
        $organizationId = $event->organizationId();
        $primitives = $event->toPrimitives();

        return [
            'id' => $bankId,
            'name' => $primitives['name'] ?? null,
            'shortName' => $primitives['shortName'] ?? null,
            'createdAt' => $primitives['createdAt'] ?? null,
            'updatedAt' => $primitives['updatedAt'] ?? null,
            ...$this->organizationScope->within($organizationId, fn (): array => [
                'accountCount' => $this->accountCountEnricher->countFor($organizationId, $bankId),
                'logoImageId' => $this->bankLogoReader->logoImageIdOf($organizationId, $bankId),
            ]),
        ];
    }
}
