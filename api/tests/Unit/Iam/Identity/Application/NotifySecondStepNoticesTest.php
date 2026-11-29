<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Application;

use DateTimeImmutable;
use Erpify\Iam\Identity\Application\NotifySecondStepNotices;
use Erpify\Iam\Identity\Application\SendSecondStepNoticeEmailBestEffort;
use Erpify\Iam\Identity\Domain\Entity\TotpFactor;
use Erpify\Iam\Identity\Domain\Entity\User;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Clock\Domain\SystemClock;
use Erpify\Tests\Double\Clock\FixedClock;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\TotpFactorMother;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\UserMother;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;

/**
 * The notices a second factor's row owes, sent from the maintenance tick: the owner once per lock, the other active
 * administrators too when the locked identity holds `ADMIN`, the owner again when an accepted code cleared enough
 * refusals — each stamped only behind a send that reached someone, so a mailer outage never buys silence.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the sweep's two read models, two repositories, mail and clock
 */
#[CoversClass(NotifySecondStepNotices::class)]
final class NotifySecondStepNoticesTest extends TestCase
{
    private const string NOW = '2041-03-07T10:15:20+00:00';

    private const string OTHER_ADMIN_ID = '0190f500-0000-7000-8000-0000000000a9';

    protected function setUp(): void
    {
        parent::setUp();
        SystemClock::set(FixedClock::at(self::NOW));
    }

    #[Test]
    public function aLockIsToldToItsOwnerOnceAndStamped(): void
    {
        $factor = $this->lockedFactor();
        $emails = new RecordingSecondStepNoticeEmailSender();

        $this->sweep(UserMother::create(), $factor, $emails)->notifyOwners();
        $this->sweep(UserMother::create(), $factor, $emails)->notifyOwners();

        $this->assertSame(['lock ' . UserMother::DEFAULT_EMAIL], $emails->sent, 'once per lock');
        $this->assertFalse($factor->awaitsLockNotice());
    }

    #[Test]
    public function anAdministratorsLockAlsoAlertsTheOtherActiveAdministrators(): void
    {
        $emails = new RecordingSecondStepNoticeEmailSender();

        $this->sweep(UserMother::create(roles: [Role::ADMIN]), $this->lockedFactor(), $emails)->notifyOwners();

        $this->assertSame(['lock ' . UserMother::DEFAULT_EMAIL, 'alert other-admin@erpify.test'], $emails->sent);
    }

    #[Test]
    public function aFailedSendStampsNothingSoTheNextTickTriesAgain(): void
    {
        $factor = $this->lockedFactor();

        $emails = new RecordingSecondStepNoticeEmailSender(new RuntimeException('smtp is down'));

        $this->sweep(UserMother::create(), $factor, $emails)->notifyOwners();

        $this->assertTrue($factor->awaitsLockNotice());
    }

    #[Test]
    public function anAcceptedCodeThatClearedRefusalsIsToldToTheOwner(): void
    {
        $factor = TotpFactorMother::enabledFor();

        for ($refusal = 0; $refusal < TotpFactor::CLEARED_FAILURES_NOTICE_THRESHOLD; ++$refusal) {
            $factor->recordRefusedCode($this->now());
        }

        $factor->acceptCode(59_000_010, $this->now());
        $emails = new RecordingSecondStepNoticeEmailSender();

        $this->sweep(UserMother::create(), $factor, $emails)->notifyOwners();

        $this->assertSame(['cleared ' . UserMother::DEFAULT_EMAIL], $emails->sent);
        $this->assertSame(0, $factor->clearedFailuresPendingNotice());
    }

    private function sweep(
        User $owner,
        TotpFactor $factor,
        RecordingSecondStepNoticeEmailSender $emails,
    ): NotifySecondStepNotices {
        $directory = new FixedSecondStepNoticeDirectory(
            [UserMother::DEFAULT_ID],
            [UserMother::DEFAULT_ID => UserMother::DEFAULT_EMAIL, self::OTHER_ADMIN_ID => 'other-admin@erpify.test'],
        );

        return new NotifySecondStepNotices(
            $directory,
            new InMemoryUserRepository($owner),
            new InMemoryTotpFactorRepository($factor),
            $directory,
            new SendSecondStepNoticeEmailBestEffort($emails, new NullLogger()),
            new InlineTransactionManager(),
            FixedClock::at(self::NOW),
        );
    }

    private function lockedFactor(): TotpFactor
    {
        $factor = TotpFactorMother::enabledFor();

        for ($refusal = 0; $refusal < TotpFactor::MAX_FAILED_CODES; ++$refusal) {
            $factor->recordRefusedCode($this->now());
        }

        return $factor;
    }

    private function now(): DateTimeImmutable
    {
        return new DateTimeImmutable(self::NOW);
    }
}
