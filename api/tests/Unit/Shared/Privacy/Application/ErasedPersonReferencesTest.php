<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Shared\Privacy\Application;

use Erpify\Shared\Privacy\Application\ErasedPersonReferences;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(ErasedPersonReferences::class)]
final class ErasedPersonReferencesTest extends TestCase
{
    public function testNothingErasedCountsZeroAndNamesNoHolder(): void
    {
        $none = ErasedPersonReferences::none();

        $this->assertSame(0, $none->total());
        $this->assertSame([], $none->byHolder());
    }

    public function testAHolderNamesItselfAndItsCount(): void
    {
        $erased = ErasedPersonReferences::heldBy('documents', 4);

        $this->assertSame(4, $erased->total());
        $this->assertSame(['documents' => 4], $erased->byHolder());
    }

    public function testAHolderThatErasedNothingIsStillNamed(): void
    {
        // An operator reading the breakdown must be able to tell "ran and found nothing" from "did not run".
        $this->assertSame(['preferences' => 0], ErasedPersonReferences::heldBy('preferences', 0)->byHolder());
    }

    public function testCombiningKeepsEachHolderApartInAStableOrder(): void
    {
        $combined = ErasedPersonReferences::heldBy('preferences', 1)
            ->with(ErasedPersonReferences::heldBy('documents', 4))
        ;

        $this->assertSame(5, $combined->total());
        $this->assertSame(['documents' => 4, 'preferences' => 1], $combined->byHolder());
    }

    public function testTwoCountsOfOneHolderAreAdded(): void
    {
        $combined = ErasedPersonReferences::heldBy('documents', 4)
            ->with(ErasedPersonReferences::heldBy('documents', 2))
        ;

        $this->assertSame(['documents' => 6], $combined->byHolder());
    }

    #[DataProvider('provideAHolderKeyThatIsNotAShortLowercaseWordIsRefusedCases')]
    public function testAHolderKeyThatIsNotAShortLowercaseWordIsRefused(string $holder): void
    {
        $this->expectException(InvalidArgumentException::class);

        ErasedPersonReferences::heldBy($holder, 1);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideAHolderKeyThatIsNotAShortLowercaseWordIsRefusedCases(): iterable
    {
        yield 'empty' => [''];
        yield 'a person id' => ['0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b'];
        yield 'upper case' => ['Documents'];
        yield 'free text' => ['documents and custody'];
        yield 'starting with a digit' => ['1documents'];
        yield 'too long' => [\str_repeat('a', 33)];
    }

    public function testANegativeCountIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        ErasedPersonReferences::heldBy('documents', -1);
    }
}
