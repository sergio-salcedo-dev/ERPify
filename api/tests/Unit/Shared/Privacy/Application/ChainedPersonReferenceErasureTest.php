<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Shared\Privacy\Application;

use Erpify\Shared\Privacy\Application\ChainedPersonReferenceErasure;
use Erpify\Tests\Unit\Shared\Privacy\Application\Double\RecordingPersonReferenceErasure;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * @internal
 */
#[CoversClass(ChainedPersonReferenceErasure::class)]
final class ChainedPersonReferenceErasureTest extends TestCase
{
    private const string SUBJECT = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b';

    public function testEveryHolderErasesTheSubjectAndIsCountedApart(): void
    {
        $documents = new RecordingPersonReferenceErasure(4, 'documents');
        $preferences = new RecordingPersonReferenceErasure(1, 'preferences');

        $erased = (new ChainedPersonReferenceErasure([$documents, $preferences]))->eraseReferencesTo(self::SUBJECT);

        $this->assertSame(5, $erased->total());
        $this->assertSame(['documents' => 4, 'preferences' => 1], $erased->byHolder());
        $this->assertSame([self::SUBJECT], $documents->erasedSubjects);
        $this->assertSame([self::SUBJECT], $preferences->erasedSubjects);
    }

    public function testWithNoHolderBehindItNothingIsErased(): void
    {
        $erased = (new ChainedPersonReferenceErasure([]))->eraseReferencesTo(self::SUBJECT);

        $this->assertSame(0, $erased->total());
        $this->assertSame([], $erased->byHolder());
    }

    public function testAHolderThatFailsStopsTheChainWithItsOwnException(): void
    {
        $failing = new RecordingPersonReferenceErasure(0, 'documents');
        $failure = new RuntimeException('the store refused the rewrite');
        $failing->onErase = static fn (): never => throw $failure;
        $after = new RecordingPersonReferenceErasure(1, 'preferences');

        try {
            (new ChainedPersonReferenceErasure([$failing, $after]))->eraseReferencesTo(self::SUBJECT);
            $this->fail('the failure of a holder must reach the caller, whose transaction it aborts');
        } catch (RuntimeException $caught) {
            $this->assertSame($failure, $caught);
        }

        $this->assertSame([], $after->erasedSubjects, 'nothing runs past a failed holder');
    }
}
