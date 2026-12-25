<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Application;

use Closure;
use Erpify\Iam\Identity\Application\SecondStepNoticeEmailSender;
use Erpify\Iam\Identity\Application\UntoldSecondStepFacts;
use Erpify\Iam\Identity\Domain\MailRecipient;
use Override;
use RuntimeException;
use SensitiveParameter;

/**
 * Records each second-step notice as `<kind> <address>`, or refuses every send when a test says the mailer is down,
 * or the sends to the addresses a test names.
 *
 * @internal
 */
final class RecordingSecondStepNoticeEmailSender implements SecondStepNoticeEmailSender
{
    /** @var list<MailRecipient> everyone a send succeeded for, in order */
    public array $recipients = [];

    /** @var list<string> */
    public array $sent = [];

    /** @var list<int> the count each recovery-code notice reported */
    public array $recoveryCodeUses = [];

    /** @var list<UntoldSecondStepFacts> what each disable or reset notice reported */
    public array $untold = [];

    /** @var list<string> addresses whose every send is refused, so a test can fail one mailbox and not the others */
    public array $failFor = [];

    /** Runs inside each send, so a test can commit a write while the mail is in flight, between read and stamp. */
    public ?Closure $onSend = null;

    /**
     * Runs at the start of every send, a refused one included, so a test can spend a sweep's wall-clock budget on a
     * mailbox that never answers.
     */
    public ?Closure $onAttempt = null;

    public function __construct(private readonly ?RuntimeException $failure = null)
    {
    }

    #[Override]
    public function sendLockNotice(#[SensitiveParameter] MailRecipient $recipient): void
    {
        $this->record('lock', $recipient);
    }

    #[Override]
    public function sendLiftedLockNotice(#[SensitiveParameter] MailRecipient $recipient): void
    {
        $this->record('lifted-lock', $recipient);
    }

    #[Override]
    public function sendAdministratorAlert(#[SensitiveParameter] MailRecipient $recipient): void
    {
        $this->record('alert', $recipient);
    }

    #[Override]
    public function sendClearedFailuresNotice(#[SensitiveParameter] MailRecipient $recipient): void
    {
        $this->record('cleared', $recipient);
    }

    #[Override]
    public function sendRecoveryCodeUsedNotice(#[SensitiveParameter] MailRecipient $recipient, int $uses): void
    {
        $this->record('recovery', $recipient);
        $this->recoveryCodeUses[] = $uses;
    }

    #[Override]
    public function sendRecoveryCodesReplacedNotice(#[SensitiveParameter] MailRecipient $recipient): void
    {
        $this->record('replaced', $recipient);
    }

    #[Override]
    public function sendFactorDisabledNotice(
        #[SensitiveParameter]
        MailRecipient $recipient,
        UntoldSecondStepFacts $untold,
    ): void {
        $this->record('disabled', $recipient);
        $this->untold[] = $untold;
    }

    #[Override]
    public function sendFactorResetNotice(
        #[SensitiveParameter]
        MailRecipient $recipient,
        UntoldSecondStepFacts $untold,
    ): void {
        $this->record('reset', $recipient);
        $this->untold[] = $untold;
    }

    #[Override]
    public function sendFactorResetAdministratorAlert(#[SensitiveParameter] MailRecipient $recipient): void
    {
        $this->record('reset-alert', $recipient);
    }

    private function record(string $kind, #[SensitiveParameter] MailRecipient $recipient): void
    {
        if ($this->onAttempt instanceof Closure) {
            ($this->onAttempt)($recipient->email);
        }

        if ($this->failure instanceof RuntimeException) {
            throw $this->failure;
        }

        if (\in_array($recipient->email, $this->failFor, true)) {
            throw new RuntimeException('smtp refused the message');
        }

        if ($this->onSend instanceof Closure) {
            ($this->onSend)();
        }

        $this->recipients[] = $recipient;
        $this->sent[] = $kind . ' ' . $recipient->email;
    }
}
