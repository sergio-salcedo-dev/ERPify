<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Application;

use Erpify\Iam\Identity\Application\SecondStepNoticeEmailSender;
use Override;
use RuntimeException;
use SensitiveParameter;

/**
 * Records each second-step notice as `<kind> <address>`, or refuses every send when a test says the mailer is down.
 *
 * @internal
 */
final class RecordingSecondStepNoticeEmailSender implements SecondStepNoticeEmailSender
{
    /** @var list<string> */
    public array $sent = [];

    public function __construct(private readonly ?RuntimeException $failure = null)
    {
    }

    #[Override]
    public function sendLockNotice(#[SensitiveParameter] string $recipientEmail): void
    {
        $this->record('lock', $recipientEmail);
    }

    #[Override]
    public function sendAdministratorAlert(#[SensitiveParameter] string $recipientEmail): void
    {
        $this->record('alert', $recipientEmail);
    }

    #[Override]
    public function sendClearedFailuresNotice(#[SensitiveParameter] string $recipientEmail): void
    {
        $this->record('cleared', $recipientEmail);
    }

    private function record(string $kind, #[SensitiveParameter] string $recipientEmail): void
    {
        if ($this->failure instanceof RuntimeException) {
            throw $this->failure;
        }

        $this->sent[] = $kind . ' ' . $recipientEmail;
    }
}
