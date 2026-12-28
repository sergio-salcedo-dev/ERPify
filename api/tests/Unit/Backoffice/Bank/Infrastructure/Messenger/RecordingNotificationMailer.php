<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Backoffice\Bank\Infrastructure\Messenger;

use Erpify\Shared\Mailer\Application\MailPhrase;
use Erpify\Shared\Mailer\Application\NotificationField;
use Erpify\Shared\Mailer\Application\NotificationMailer;
use Erpify\Shared\Mailer\Application\NotificationRecipient;
use Override;
use Throwable;

/**
 * In-memory {@see NotificationMailer} that records the last send and can simulate a transport
 * failure.
 *
 * @internal
 */
final class RecordingNotificationMailer implements NotificationMailer
{
    public int $sendCalls = 0;

    public ?MailPhrase $lastSubject = null;

    /** @var list<NotificationField> */
    public array $lastFields = [];

    /** @var list<string> every mailbox a send was attempted to, in order */
    public array $mailboxes = [];

    /**
     * @param string|null $failsFor the one mailbox the failure is for, or every mailbox
     */
    public function __construct(
        private readonly ?Throwable $sendFailure = null,
        private readonly ?string $failsFor = null,
    ) {
    }

    #[Override]
    public function send(
        NotificationRecipient $recipient,
        MailPhrase $subject,
        array $fields,
        ?string $correlationLabel = null,
    ): void {
        ++$this->sendCalls;
        $this->mailboxes[] = $recipient->email;
        $this->lastSubject = $subject;
        $this->lastFields = $fields;

        if ($this->sendFailure instanceof Throwable && \in_array($this->failsFor, [null, $recipient->email], true)) {
            throw $this->sendFailure;
        }
    }
}
