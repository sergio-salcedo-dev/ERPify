<?php

declare(strict_types=1);

namespace Erpify\Backoffice\Bank\Infrastructure\Messenger;

use DateTimeImmutable;
use DateTimeInterface;
use Erpify\Backoffice\Bank\Domain\Event\BankCreatedDomainEvent;
use Erpify\Backoffice\Bank\Domain\Event\BankUpdatedDomainEvent;
use Erpify\Shared\Mailer\Application\AdministratorNotice;
use Erpify\Shared\Mailer\Application\MailPhrase;
use Erpify\Shared\Mailer\Application\NotificationField;
use Erpify\Shared\Mailer\Application\SendAdministratorNotice;
use Erpify\Shared\Tenancy\Infrastructure\Messenger\TenantBound;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Tells the administrators of the bank's organization, which the event names, that it changed. Who they are,
 * and that each hears once, is {@see SendAdministratorNotice}'s.
 */
#[TenantBound]
final readonly class SendEmailOnBankChanged
{
    public function __construct(
        private SendAdministratorNotice $administrators,
    ) {
    }

    #[AsMessageHandler]
    public function onBankCreated(BankCreatedDomainEvent $bankCreatedDomainEvent): void
    {
        $this->tell($bankCreatedDomainEvent, new MailPhrase('bank.created.subject'));
    }

    #[AsMessageHandler]
    public function onBankUpdated(BankUpdatedDomainEvent $bankUpdatedDomainEvent): void
    {
        $this->tell($bankUpdatedDomainEvent, new MailPhrase('bank.updated.subject'));
    }

    private function tell(
        BankCreatedDomainEvent|BankUpdatedDomainEvent $domainEvent,
        MailPhrase $subject,
    ): void {
        $this->administrators->send(new AdministratorNotice(
            $domainEvent->eventId(),
            self::class,
            $domainEvent->organizationId(),
            $domainEvent::eventName(),
            $subject,
            $this->fieldsOf($domainEvent),
        ));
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
}
