<?php

declare(strict_types=1);

namespace Erpify\Shared\Mailer\Application;

use Erpify\Shared\Event\Application\DomainEventHandlerDeduplicator;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Mails a notice to every active administrator of its organization, once however often its message is delivered.
 */
final readonly class SendAdministratorNotice
{
    public function __construct(
        private DomainEventHandlerDeduplicator $domainEventHandlerDeduplicator,
        private NotificationMailer $notificationMailer,
        private OrganizationAdministratorMailboxes $administrators,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @throws Throwable the first failure, when there was somebody to tell and nobody was reached
     */
    public function send(AdministratorNotice $notice): void
    {
        // why: Messenger delivery is at-least-once, and an email is not idempotent — a
        // redelivery after a successful send would mail the recipients twice. Claim the
        // (id, handler) pair first; a notice that failed for everybody releases the claim so the
        // transport's retry can attempt it again. Residual: if send() dispatched the mail
        // and then threw, the release re-opens the claim and the retry re-sends — accepted,
        // because for a notification mail guaranteed delivery beats exactly-once.
        if (!$this->domainEventHandlerDeduplicator->claim($notice->id, $notice->handler)) {
            return;
        }

        try {
            $this->sendToEveryAdministrator($notice);
        } catch (Throwable $throwable) {
            $this->releaseClaim($notice);

            throw $throwable;
        }
    }

    /**
     * A mailbox that is refused never keeps the others from hearing. Any other failure ends the round: the server is
     * not answering, and each further attempt would wait for it again.
     *
     * Reaching anyone discharges the notice: a retry would mail again those already reached. Failing for everybody is
     * what the transport retries. An organization with no active administrator has nobody to fail for, so its notice is
     * discharged too, and logged.
     *
     * @throws Throwable
     */
    private function sendToEveryAdministrator(AdministratorNotice $notice): void
    {
        $administrators = $this->administrators->of($notice->organizationId);
        $failure = null;
        $reached = 0;

        foreach ($administrators as $administrator) {
            try {
                $this->notificationMailer->send($administrator, $notice->subject, $notice->fields, $notice->event);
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
            $this->logger->warning('A notice did not reach every administrator of its organization.', [
                'event' => $notice->event,
                'eventId' => $notice->id,
                'organizationId' => $notice->organizationId,
                'reached' => $reached,
                'missed' => \count($administrators) - $reached,
                'exception_class' => $failure instanceof Throwable ? $failure::class : null,
            ]);
        }
    }

    private function releaseClaim(AdministratorNotice $notice): void
    {
        try {
            $this->domainEventHandlerDeduplicator->release($notice->id, $notice->handler);
        } catch (Throwable $throwable) {
            // why: the send failure is the real error the transport must see; a release
            // failure on top must not mask it. Log it (the claim then lingers, suppressing
            // the retry — the at-most-once sliver) and let the original exception propagate.
            $this->logger->warning('Failed to release domain-event handler claim after a send failure.', [
                'eventId' => $notice->id,
                'handler' => $notice->handler,
                'exception' => $throwable,
            ]);
        }
    }
}
