<?php

declare(strict_types=1);

namespace Erpify\Backoffice\Bank\Infrastructure\Messenger;

use DateTimeImmutable;
use DateTimeInterface;
use Erpify\Backoffice\Bank\Domain\Event\BankCreatedDomainEvent;
use Erpify\Backoffice\Bank\Domain\Event\BankUpdatedDomainEvent;
use Erpify\Shared\Event\Application\DomainEventHandlerDeduplicator;
use Erpify\Shared\Mailer\Application\MailPhrase;
use Erpify\Shared\Mailer\Application\NotificationField;
use Erpify\Shared\Mailer\Application\NotificationMailer;
use Erpify\Shared\Mailer\Application\OrganizationAdministratorMailboxes;
use Erpify\Shared\Tenancy\Infrastructure\Messenger\TenantBound;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Throwable;

/**
 * Tells the administrators of the bank's organization, which the event names, that it changed. Formatting is delegated
 * to {@see NotificationMailer}.
 */
#[TenantBound]
final readonly class SendEmailOnBankChanged
{
    public function __construct(
        private DomainEventHandlerDeduplicator $domainEventHandlerDeduplicator,
        private NotificationMailer $notificationMailer,
        private OrganizationAdministratorMailboxes $administrators,
        #[Autowire(service: 'monolog.logger.observability')]
        private LoggerInterface $logger,
    ) {
    }

    #[AsMessageHandler]
    public function onBankCreated(BankCreatedDomainEvent $bankCreatedDomainEvent): void
    {
        $this->sendOnce($bankCreatedDomainEvent, new MailPhrase('bank.created.subject'));
    }

    #[AsMessageHandler]
    public function onBankUpdated(BankUpdatedDomainEvent $bankUpdatedDomainEvent): void
    {
        $this->sendOnce($bankUpdatedDomainEvent, new MailPhrase('bank.updated.subject'));
    }

    private function sendOnce(
        BankCreatedDomainEvent|BankUpdatedDomainEvent $domainEvent,
        MailPhrase $subject,
    ): void {
        // why: Messenger delivery is at-least-once, and an email is not idempotent — a
        // redelivery after a successful send would mail the recipients twice. Claim the
        // (eventId, handler) pair first; an event that reached nobody releases the claim so the
        // transport's retry can attempt it again. Residual: if send() dispatched the mail
        // and then threw, the release re-opens the claim and the retry re-sends — accepted,
        // because for a notification mail guaranteed delivery beats exactly-once.
        if (!$this->domainEventHandlerDeduplicator->claim($domainEvent->eventId(), self::class)) {
            return;
        }

        try {
            $this->sendToEveryAdministrator($domainEvent, $subject);
        } catch (Throwable $throwable) {
            $this->releaseClaim($domainEvent->eventId());

            throw $throwable;
        }
    }

    /**
     * Every administrator is sent to, a failed send included, so one dead mailbox never keeps the others from hearing.
     * Reaching anyone discharges the event: a retry would mail again those already reached. Reaching nobody is the
     * failure the transport retries.
     *
     * @throws Throwable the first failure, when nobody was reached
     */
    private function sendToEveryAdministrator(
        BankCreatedDomainEvent|BankUpdatedDomainEvent $domainEvent,
        MailPhrase $subject,
    ): void {
        $fields = $this->fieldsOf($domainEvent);
        $failures = [];
        $reached = 0;

        foreach ($this->administrators->of($domainEvent->organizationId()) as $administrator) {
            try {
                $this->notificationMailer->send($administrator, $subject, $fields, $domainEvent::eventName());
                ++$reached;
            } catch (Throwable $throwable) {
                $failures[] = $throwable;
            }
        }

        if ([] === $failures) {
            return;
        }

        if (0 === $reached) {
            throw $failures[0];
        }

        $this->logger->warning('A bank notice did not reach every administrator of its organization.', [
            'eventId' => $domainEvent->eventId(),
            'reached' => $reached,
            'failed' => \count($failures),
            'exception_class' => $failures[0]::class,
        ]);
    }

    /**
     * @return list<NotificationField>
     */
    private function fieldsOf(BankCreatedDomainEvent|BankUpdatedDomainEvent $domainEvent): array
    {
        $bank = $domainEvent->toPrimitives();

        return [
            new NotificationField(new MailPhrase('bank.field.name'), $bank['name'] ?? ''),
            new NotificationField(new MailPhrase('bank.field.code'), $bank['shortName'] ?? ''),
            new NotificationField(new MailPhrase('bank.field.created_at'), $this->instant($bank['createdAt'] ?? '')),
            new NotificationField(new MailPhrase('bank.field.updated_at'), $this->instant($bank['updatedAt'] ?? '')),
        ];
    }

    /** An instant the event does not spell as one is shown as it came: it is no reason to lose the mail. */
    private function instant(string $value): DateTimeImmutable|string
    {
        $instant = DateTimeImmutable::createFromFormat(DateTimeInterface::ATOM, $value);

        return $instant instanceof DateTimeImmutable ? $instant : $value;
    }

    private function releaseClaim(string $eventId): void
    {
        try {
            $this->domainEventHandlerDeduplicator->release($eventId, self::class);
        } catch (Throwable $throwable) {
            // why: the send failure is the real error the transport must see; a release
            // failure on top must not mask it. Log it (the claim then lingers, suppressing
            // the retry — the at-most-once sliver) and let the original exception propagate.
            $this->logger->warning('Failed to release domain-event handler claim after a send failure.', [
                'eventId' => $eventId,
                'handler' => self::class,
                'exception' => $throwable,
            ]);
        }
    }
}
