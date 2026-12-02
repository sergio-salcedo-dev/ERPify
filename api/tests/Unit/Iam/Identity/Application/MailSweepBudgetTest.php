<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Application;

use Erpify\Iam\Identity\Application\MailSweepBudget;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The budget allows another send until its wall-clock time is spent, the boundary belonging to the next tick, and
 * the first send it refuses is the one that ends the sweep: it never allows one again.
 *
 * @internal
 */
#[CoversClass(MailSweepBudget::class)]
final class MailSweepBudgetTest extends TestCase
{
    public function testAllowsSendsUntilItsTimeIsSpent(): void
    {
        $clock = ManualClock::at('2041-03-07T10:15:20+00:00');
        $budget = MailSweepBudget::startingNow($clock);

        $this->assertTrue($budget->allowsAnotherSend());

        $clock->advance('PT14S');
        $this->assertTrue($budget->allowsAnotherSend());
        $this->assertFalse($budget->refusedASend());

        $clock->advance('PT1S');
        $this->assertFalse($budget->allowsAnotherSend(), 'a budget spent to the second refuses the send');
        $this->assertTrue($budget->refusedASend());
    }

    public function testAPassedDeadlineIsNotARefusalUntilASendAsks(): void
    {
        $clock = ManualClock::at('2041-03-07T10:15:20+00:00');
        $budget = MailSweepBudget::startingNow($clock);

        $clock->advance('PT1M');

        $this->assertFalse($budget->refusedASend(), 'a sweep that sent nothing past its deadline was not cut short');
    }
}
