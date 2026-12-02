<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Infrastructure\Messenger\Maintenance;

use DateTimeImmutable;
use Erpify\Iam\Identity\Application\NotifySecondStepNotices;
use Erpify\Iam\Identity\Application\SendSecondStepNoticeEmailBestEffort;
use Erpify\Iam\Identity\Domain\Entity\TotpFactor;
use Erpify\Iam\Identity\Infrastructure\Messenger\Maintenance\NotifySecondStepNoticesHandler;
use Erpify\Iam\Identity\Infrastructure\Messenger\Maintenance\NotifySecondStepNoticesMessage;
use Erpify\Shared\Clock\Domain\SystemClock;
use Erpify\Tests\Double\Clock\FixedClock;
use Erpify\Tests\Unit\Iam\Identity\Application\FixedSecondStepNoticeDirectory;
use Erpify\Tests\Unit\Iam\Identity\Application\InlineTransactionManager;
use Erpify\Tests\Unit\Iam\Identity\Application\InMemoryTotpFactorRepository;
use Erpify\Tests\Unit\Iam\Identity\Application\InMemoryUserRepository;
use Erpify\Tests\Unit\Iam\Identity\Application\RecordingSecondStepNoticeEmailSender;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\TotpFactorMother;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\UserMother;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Random\Randomizer;

/**
 * Each tick runs the sweep: a pure edge, so the one thing to prove is that the message reaches it.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the sweep is real, assembled over its in-memory collaborators
 */
#[CoversClass(NotifySecondStepNoticesHandler::class)]
final class NotifySecondStepNoticesHandlerTest extends TestCase
{
    private const string AT = '2041-03-07T10:15:20+00:00';

    protected function setUp(): void
    {
        parent::setUp();
        SystemClock::set(FixedClock::at(self::AT));
    }

    #[Test]
    public function aTickRunsTheSweep(): void
    {
        $factor = TotpFactorMother::enabledFor();

        for ($refusal = 0; $refusal < TotpFactor::MAX_FAILED_CODES; ++$refusal) {
            $factor->recordRefusedCode(new DateTimeImmutable(self::AT));
        }

        $emails = new RecordingSecondStepNoticeEmailSender();
        $directory = new FixedSecondStepNoticeDirectory([UserMother::DEFAULT_ID], []);

        (new NotifySecondStepNoticesHandler(new NotifySecondStepNotices(
            $directory,
            new InMemoryUserRepository(UserMother::create()),
            new InMemoryTotpFactorRepository($factor),
            new SendSecondStepNoticeEmailBestEffort($emails, new NullLogger()),
            new InlineTransactionManager(),
            FixedClock::at(self::AT),
            new Randomizer(),
        )))(new NotifySecondStepNoticesMessage());

        $this->assertSame(['lock ' . UserMother::DEFAULT_EMAIL], $emails->sent);
        $this->assertFalse($factor->awaitsLockNotice());
    }
}
