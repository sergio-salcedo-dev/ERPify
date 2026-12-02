<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Application;

use Erpify\Iam\Identity\Application\MailSweepBudget;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The budget allows another candidate until its wall-clock time is spent, the boundary belonging to the next tick.
 *
 * @internal
 */
#[CoversClass(MailSweepBudget::class)]
final class MailSweepBudgetTest extends TestCase
{
    public function testAllowsCandidatesUntilItsTimeIsSpent(): void
    {
        $clock = ManualClock::at('2041-03-07T10:15:20+00:00');
        $budget = MailSweepBudget::startingNow($clock);

        $this->assertTrue($budget->allowsAnother());

        $clock->advance('PT59S');
        $this->assertTrue($budget->allowsAnother());

        $clock->advance('PT1S');
        $this->assertFalse($budget->allowsAnother(), 'a budget spent to the second leaves the rest to the next tick');
    }
}
