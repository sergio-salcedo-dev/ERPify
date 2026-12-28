<?php

declare(strict_types=1);

namespace Erpify\Backoffice\Bank\Infrastructure\Messenger;

use DateTimeImmutable;
use DateTimeInterface;
use Erpify\Backoffice\Bank\Domain\Event\BankCreatedDomainEvent;
use Erpify\Backoffice\Bank\Domain\Event\BankUpdatedDomainEvent;
use Erpify\Shared\Event\Application\DomainEventHandlerDeduplicator;
use Erpify\Shared\Mailer\Application\MailboxRefused;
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
        // (eventId, handler) pair first; a notice that failed for everybody releases the claim so the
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
     * A mailbox that is refused never keeps the others from hearing. Any other failure ends the round: the server is
     * not answering, and each further attempt would wait for it again.
     *
     * Reaching anyone discharges the event: a retry would mail again those already reached. Failing for everybody is
     * what the transport retries. An organization with no active administrator has nobody to fail for, so its notice is
     * discharged too, and logged.
     *
     * @throws Throwable the first failure, when there was somebody to tell and nobody was reached
     */
    private function sendToEveryAdministrator(
        BankCreatedDomainEvent|BankUpdatedDomainEvent $domainEvent,
        MailPhrase $subject,
    ): void {
        $fields = $this->fieldsOf($domainEvent);
        $administrators = $this->administrators->of($domainEvent->organizationId());
        $failure = null;
        $reached = 0;

        foreach ($administrators as $administrator) {
            try {
                $this->notificationMailer->send($administrator, $subject, $fields, $domainEvent::eventName());
                ++$reached;
            } catch (MailboxRefused $mailboxRefused) {
                $failure ??= $mailboxRefused;
            } catch (Throwable $throwable) {
                $failure ??= $throwable;

                break;
            }
        }

        if (0 === $reached && $failure instanceof Throwable) {
            throw $failure;
        }

        if (0 === $reached || $failure instanceof Throwable) {
            $this->logger->warning('A bank notice did not reach every administrator of its organization.', [
                'eventId' => $domainEvent->eventId(),
                'organizationId' => $domainEvent->organizationId(),
                'reached' => $reached,
                'missed' => \count($administrators) - $reached,
                'exception_class' => $failure instanceof Throwable ? $failure::class : null,
            ]);
        }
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
