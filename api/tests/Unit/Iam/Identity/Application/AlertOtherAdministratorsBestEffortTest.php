<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Application;

use Erpify\Iam\Identity\Application\AlertOtherAdministratorsBestEffort;
use Erpify\Iam\Identity\Application\SendSecondStepNoticeEmailBestEffort;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\UserMother;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * The post-commit administrators' alerts: every other active administrator, a dead mailbox not stopping the rest, and
 * an unreadable address book reported once on the always-on channel, never thrown and never naming an address.
 *
 * @internal
 */
#[CoversClass(AlertOtherAdministratorsBestEffort::class)]
final class AlertOtherAdministratorsBestEffortTest extends TestCase
{
    private const string FIRST = 'first-admin@erpify.test';

    private const string SECOND = 'second-admin@erpify.test';

    #[Test]
    public function everyOtherAdministratorIsAlertedPastADeadMailbox(): void
    {
        $emails = new RecordingSecondStepNoticeEmailSender();
        $emails->failFor = [self::FIRST];

        $alerts = $this->alerts($emails, new FixedSecondStepNoticeDirectory([], [
            UserMother::DEFAULT_ID => UserMother::DEFAULT_EMAIL,
            '0190f500-0000-7000-8000-0000000000b1' => self::FIRST,
            '0190f500-0000-7000-8000-0000000000b2' => self::SECOND,
        ]));
        $alerts->ofSecondStepLock(UserMother::DEFAULT_ID);
        $alerts->ofFactorReset(UserMother::DEFAULT_ID);

        $this->assertSame(['alert ' . self::SECOND, 'reset-alert ' . self::SECOND], $emails->sent);
    }

    #[Test]
    public function anUnreadableAddressBookIsReportedAndNeverThrown(): void
    {
        $logger = new RecordingLogger();

        (new AlertOtherAdministratorsBestEffort(
            new UnreadableAdministratorAddressBook(),
            new SendSecondStepNoticeEmailBestEffort(new RecordingSecondStepNoticeEmailSender(), new NullLogger()),
            $logger,
        ))->ofSecondStepLock(UserMother::DEFAULT_ID);

        $this->assertCount(1, $logger->records);
        $this->assertSame('warning', $logger->records[0]['level']);
        $this->assertSame(['exception'], \array_keys($logger->records[0]['context']));
    }

    private function alerts(
        RecordingSecondStepNoticeEmailSender $emails,
        FixedSecondStepNoticeDirectory $addresses,
    ): AlertOtherAdministratorsBestEffort {
        return new AlertOtherAdministratorsBestEffort(
            $addresses,
            new SendSecondStepNoticeEmailBestEffort($emails, new NullLogger()),
            new NullLogger(),
        );
    }
}
