<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Shared\Privacy\Application;

use Erpify\Shared\Privacy\Application\ChainedPersonReferenceErasure;
use Erpify\Tests\Unit\Shared\Privacy\Application\Double\RecordingPersonReferenceErasure;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(ChainedPersonReferenceErasure::class)]
final class ChainedPersonReferenceErasureTest extends TestCase
{
    private const string SUBJECT = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b';

    public function testEveryContextErasesTheSubjectAndTheCountsAreSummed(): void
    {
        $documents = new RecordingPersonReferenceErasure(4);
        $preferences = new RecordingPersonReferenceErasure(1);

        $erased = (new ChainedPersonReferenceErasure([$documents, $preferences]))->eraseReferencesTo(self::SUBJECT);

        $this->assertSame(5, $erased);
        $this->assertSame([self::SUBJECT], $documents->erasedSubjects);
        $this->assertSame([self::SUBJECT], $preferences->erasedSubjects);
    }

    public function testWithNoContextBehindItNothingIsErased(): void
    {
        $this->assertSame(0, (new ChainedPersonReferenceErasure([]))->eraseReferencesTo(self::SUBJECT));
    }
}
