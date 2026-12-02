<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Application;

use Closure;
use Erpify\Iam\Identity\Application\SecondStepNoticeEmailSender;
use Erpify\Iam\Identity\Application\UntoldSecondStepFacts;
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
    public function sendLockNotice(#[SensitiveParameter] string $recipientEmail): void
    {
        $this->record('lock', $recipientEmail);
    }

    #[Override]
    public function sendLiftedLockNotice(#[SensitiveParameter] string $recipientEmail): void
    {
        $this->record('lifted-lock', $recipientEmail);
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

    #[Override]
    public function sendRecoveryCodeUsedNotice(#[SensitiveParameter] string $recipientEmail, int $uses): void
    {
        $this->record('recovery', $recipientEmail);
        $this->recoveryCodeUses[] = $uses;
    }

    #[Override]
    public function sendRecoveryCodesReplacedNotice(#[SensitiveParameter] string $recipientEmail): void
    {
        $this->record('replaced', $recipientEmail);
    }

    #[Override]
    public function sendFactorDisabledNotice(
        #[SensitiveParameter]
        string $recipientEmail,
        UntoldSecondStepFacts $untold,
    ): void {
        $this->record('disabled', $recipientEmail);
        $this->untold[] = $untold;
    }

    #[Override]
    public function sendFactorResetNotice(
        #[SensitiveParameter]
        string $recipientEmail,
        UntoldSecondStepFacts $untold,
    ): void {
        $this->record('reset', $recipientEmail);
        $this->untold[] = $untold;
    }

    #[Override]
    public function sendFactorResetAdministratorAlert(#[SensitiveParameter] string $recipientEmail): void
    {
        $this->record('reset-alert', $recipientEmail);
    }

    private function record(string $kind, #[SensitiveParameter] string $recipientEmail): void
    {
        if ($this->onAttempt instanceof Closure) {
            ($this->onAttempt)($recipientEmail);
        }

        if ($this->failure instanceof RuntimeException) {
            throw $this->failure;
        }

        if (\in_array($recipientEmail, $this->failFor, true)) {
            throw new RuntimeException('smtp refused the message');
        }

        if ($this->onSend instanceof Closure) {
            ($this->onSend)();
        }

        $this->sent[] = $kind . ' ' . $recipientEmail;
    }
}
