<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Backoffice\Bank\Infrastructure\Messenger;

use Erpify\Shared\Mailer\Application\MailPhrase;
use Erpify\Shared\Mailer\Application\NotificationField;
use Erpify\Shared\Mailer\Application\NotificationMailer;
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

    public function __construct(
        private readonly ?Throwable $sendFailure = null,
    ) {
    }

    #[Override]
    public function send(string $to, MailPhrase $subject, array $fields, ?string $correlationLabel = null): void
    {
        ++$this->sendCalls;
        $this->lastSubject = $subject;
        $this->lastFields = $fields;

        if ($this->sendFailure instanceof Throwable) {
            throw $this->sendFailure;
        }
    }
}
