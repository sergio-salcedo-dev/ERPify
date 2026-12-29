<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Backoffice\BankAccount\Application;

use Erpify\Backoffice\BankAccount\Application\SubjectErasureResult;
use Erpify\Backoffice\BankAccount\Application\SubjectStanding;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(SubjectErasureResult::class)]
final class SubjectErasureResultTest extends TestCase
{
    #[Test]
    public function itExposesWhatWasErased(): void
    {
        $result = SubjectErasureResult::erased(
            'BankAccount:0197f2b4-0000-7000-8000-000000000000',
            true,
            false,
        );

        $this->assertSame('BankAccount:0197f2b4-0000-7000-8000-000000000000', $result->encryptionScopeId);
        $this->assertSame(SubjectStanding::ToErase, $result->standing);
        $this->assertTrue($result->liveRecordErased);
        $this->assertFalse($result->keyDestroyed);
    }

    #[Test]
    public function aSubjectLeftUntouchedKeepsWhyAndErasedNothing(): void
    {
        $result = SubjectErasureResult::untouched('BankAccount:x', SubjectStanding::NeverHeld);

        $this->assertSame(SubjectStanding::NeverHeld, $result->standing);
        $this->assertFalse($result->erasedAnything());
    }

    #[Test]
    #[TestWith([true, true, true])]
    #[TestWith([true, false, true])]
    #[TestWith([false, true, true])]
    #[TestWith([false, false, false])]
    public function erasedAnythingIsTrueWhenEitherEffectHappened(
        bool $liveRecordErased,
        bool $keyDestroyed,
        bool $expected,
    ): void {
        $result = SubjectErasureResult::erased('BankAccount:x', $liveRecordErased, $keyDestroyed);

        $this->assertSame($expected, $result->erasedAnything());
    }
}
