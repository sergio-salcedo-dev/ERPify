<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Documents\Document\Application\Upload;

use Erpify\Documents\Document\Application\Upload\SweepBudget;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(SweepBudget::class)]
final class SweepBudgetTest extends TestCase
{
    #[Test]
    public function aRunEndsOnceItHasFinishedItsLimit(): void
    {
        $budget = new SweepBudget(2);
        $budget->finished('a');
        $this->assertFalse($budget->exhausted());

        $budget->finished('b');

        $this->assertTrue($budget->exhausted());
        $this->assertSame(2, $budget->finishedCount());
    }

    #[Test]
    public function aLimitOfNothingIsSpentFromTheStart(): void
    {
        $this->assertTrue((new SweepBudget(0))->exhausted());
    }

    #[Test]
    public function aRunEndsOnceItHasExaminedAMultipleOfItsLimitAndFinishedNothing(): void
    {
        $budget = new SweepBudget(1);

        for ($item = 1; $item < SweepBudget::EXAMINED_PER_LIMIT; ++$item) {
            $budget->passed('organization ' . $item);
        }

        $this->assertFalse($budget->exhausted());
        $budget->passed('a');
        $this->assertTrue($budget->exhausted());
        $this->assertSame(0, $budget->finishedCount());
    }

    #[Test]
    public function anOrganizationWhoseItemsAreAllLeftAsTheyAreHasItsShareOfTheRunAndNoMore(): void
    {
        $budget = new SweepBudget(1);

        for ($item = 1; $item < SweepBudget::EXAMINED_PER_ORGANIZATION; ++$item) {
            $budget->passed('stuck');
        }

        $this->assertFalse($budget->leavesOut('stuck'));
        $budget->passed('stuck');

        $this->assertTrue($budget->leavesOut('stuck'));
        $this->assertSame(['stuck'], $budget->leftOut());
        $this->assertSame([], $budget->setAside(), 'nothing of it failed, so nothing is reported');
        $this->assertFalse($budget->leavesOut('next'));
        $this->assertFalse($budget->exhausted());
    }

    #[Test]
    public function failuresInARowSetAsideTheirOwnOrganizationAndTheRunGoesOn(): void
    {
        $budget = new SweepBudget(100);
        $this->failUntilSetAside($budget, 'broken');
        $budget->failed('healthy');

        $this->assertTrue($budget->leavesOut('broken'));
        $this->assertFalse($budget->leavesOut('healthy'));
        $this->assertSame(['broken'], $budget->setAside());
        $this->assertSame(['broken'], $budget->leftOut());
        $this->assertFalse($budget->exhausted());
    }

    #[Test]
    public function anItemThatWorkedOrWasLeftAsItIsEndsTheRowOfFailures(): void
    {
        $budget = new SweepBudget(100);

        foreach (['finished', 'passed'] as $ending) {
            for ($failure = 1; $failure < SweepBudget::MAX_CONSECUTIVE_FAILURES; ++$failure) {
                $budget->failed('a');
            }

            'finished' === $ending ? $budget->finished('a') : $budget->passed('a');
            $budget->failed('a');
            $this->assertFalse($budget->leavesOut('a'), $ending);
            $budget->passed('a');
        }
    }

    #[Test]
    public function aRunEndsWhenSoManyOrganizationsFailThatTheCauseIsNotTheirs(): void
    {
        $budget = new SweepBudget(1_000);

        for ($organization = 1; $organization < SweepBudget::MAX_ORGANIZATIONS_SET_ASIDE; ++$organization) {
            $this->failUntilSetAside($budget, 'organization ' . $organization);
        }

        $this->assertFalse($budget->exhausted());
        $this->failUntilSetAside($budget, 'the last one');
        $this->assertTrue($budget->exhausted());
    }

    private function failUntilSetAside(SweepBudget $budget, string $organizationId): void
    {
        for ($failure = 0; $failure < SweepBudget::MAX_CONSECUTIVE_FAILURES; ++$failure) {
            $budget->failed($organizationId);
        }
    }
}
