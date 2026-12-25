<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Application;

use Closure;
use Erpify\Iam\Identity\Application\SendSecondStepNoticeEmailBestEffort;
use Erpify\Iam\Identity\Application\UntoldSecondStepFacts;
use Erpify\Iam\Identity\Domain\MailRecipient;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Each notice reports whether it reached the mailer, so the sweep stamps only behind a send that succeeded; a failed
 * send is absorbed with a warning that names the notice and never the address.
 *
 * @internal
 */
#[CoversClass(SendSecondStepNoticeEmailBestEffort::class)]
final class SendSecondStepNoticeEmailBestEffortTest extends TestCase
{
    private const string RECIPIENT = 'owner@erpify.test';

    private const string RECIPIENT_ID = '0190b0d2-7a51-7a30-9d1c-0f4f5a6b7c8d';

    #[Test]
    #[DataProvider('provideNoticeCases')]
    public function aDeliveredNoticeReportsItWasSent(Closure $notice, string $kind): void
    {
        $emails = new RecordingSecondStepNoticeEmailSender();
        $logger = new RecordingLogger();

        $this->assertTrue($notice(new SendSecondStepNoticeEmailBestEffort($emails, $logger), self::recipient()));
        $this->assertSame([$kind . ' ' . self::RECIPIENT], $emails->sent);
        $this->assertSame([], $logger->records);
    }

    #[Test]
    #[DataProvider('provideNoticeCases')]
    public function aFailedSendIsAbsorbedReportedAndLeftUnstamped(Closure $notice, string $kind): void
    {
        $failure = new RuntimeException('smtp is down');
        $logger = new RecordingLogger();
        $sender = new SendSecondStepNoticeEmailBestEffort(new RecordingSecondStepNoticeEmailSender($failure), $logger);

        $this->assertFalse($notice($sender, self::recipient()));
        $this->assertCount(1, $logger->records, 'one warning for the failed ' . $kind . ' notice');
        $this->assertSame('warning', $logger->records[0]['level']);
        $this->assertSame($failure, $logger->records[0]['context']['exception'] ?? null);
        $this->assertStringNotContainsString(self::RECIPIENT, \json_encode($logger->records, JSON_THROW_ON_ERROR));
    }

    /**
     * @return iterable<string, array{Closure(SendSecondStepNoticeEmailBestEffort, MailRecipient): bool, string}>
     */
    public static function provideNoticeCases(): iterable
    {
        yield 'the lock notice' => [
            static fn (SendSecondStepNoticeEmailBestEffort $sender, MailRecipient $to): bool => $sender
                ->sendLockNotice($to),
            'lock',
        ];
        yield 'the lifted lock notice' => [
            static fn (SendSecondStepNoticeEmailBestEffort $sender, MailRecipient $to): bool => $sender
                ->sendLiftedLockNotice($to),
            'lifted-lock',
        ];
        yield 'the administrator alert' => [
            static fn (SendSecondStepNoticeEmailBestEffort $sender, MailRecipient $to): bool => $sender
                ->sendAdministratorAlert($to),
            'alert',
        ];
        yield 'the cleared-refusals notice' => [
            static fn (SendSecondStepNoticeEmailBestEffort $sender, MailRecipient $to): bool => $sender
                ->sendClearedFailuresNotice($to),
            'cleared',
        ];
        yield 'the recovery-code notice' => [
            static fn (SendSecondStepNoticeEmailBestEffort $sender, MailRecipient $to): bool => $sender
                ->sendRecoveryCodeUsedNotice($to, 2),
            'recovery',
        ];
        yield 'the recovery codes replaced notice' => [
            static fn (SendSecondStepNoticeEmailBestEffort $sender, MailRecipient $to): bool => $sender
                ->sendRecoveryCodesReplacedNotice($to),
            'replaced',
        ];
        yield 'the factor disabled notice' => [
            static fn (SendSecondStepNoticeEmailBestEffort $sender, MailRecipient $to): bool => $sender
                ->sendFactorDisabledNotice($to, new UntoldSecondStepFacts(1, 0, false)),
            'disabled',
        ];
        yield 'the factor reset notice' => [
            static fn (SendSecondStepNoticeEmailBestEffort $sender, MailRecipient $to): bool => $sender
                ->sendFactorResetNotice($to, new UntoldSecondStepFacts(0, 0, true)),
            'reset',
        ];
        yield 'the factor reset administrator alert' => [
            static fn (SendSecondStepNoticeEmailBestEffort $sender, MailRecipient $to): bool => $sender
                ->sendFactorResetAdministratorAlert($to),
            'reset-alert',
        ];
    }

    private static function recipient(): MailRecipient
    {
        return new MailRecipient(self::RECIPIENT_ID, self::RECIPIENT);
    }
}
