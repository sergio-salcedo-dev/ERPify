<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Shared\Persistence\Infrastructure\Role;

use Erpify\Shared\Persistence\Infrastructure\Role\ScramVerifier;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * That the server accepts one is shown by the application connecting at all: its role's password is set from it.
 *
 * @internal
 */
#[CoversClass(ScramVerifier::class)]
final class ScramVerifierTest extends TestCase
{
    /** The exchange RFC 7677 gives as its example, whose user has the password "pencil". */
    private const string OF_PENCIL = 'SCRAM-SHA-256$4096:W22ZaJ0SNY7soEsUEjb6gQ==$'
        . 'WG5d8oPm3OtcPnkdi4Uo7BkeZkBFzpcXkuLmtbsT4qY=:wfPLwcE6nTWhTAmQ7tl2KeoiWGPlZqQxSrmfPwDl2dU=';

    #[Test]
    public function itMatchesThePasswordItWasMadeOfAndNoOther(): void
    {
        $verifier = ScramVerifier::of('correct-horse');

        $this->assertStringNotContainsString('correct-horse', $verifier);
        $this->assertTrue(ScramVerifier::matches($verifier, 'correct-horse'));
        $this->assertFalse(ScramVerifier::matches($verifier, 'correct-horsf'));
        $this->assertNotSame($verifier, ScramVerifier::of('correct-horse'), 'the salt is not random');
    }

    #[Test]
    public function itComputesWhatTheStandardSays(): void
    {
        $this->assertTrue(ScramVerifier::matches(self::OF_PENCIL, 'pencil'));
    }

    #[DataProvider('provideWhatIsNotAVerifierMatchesNothingCases')]
    #[Test]
    public function whatIsNotAVerifierMatchesNothing(string $stored): void
    {
        $this->assertFalse(ScramVerifier::matches($stored, 'pencil'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideWhatIsNotAVerifierMatchesNothingCases(): iterable
    {
        yield 'empty' => [''];
        yield 'an md5 password' => ['md5' . \md5('pencilapp')];
        yield 'a salt that is not base64' => ['SCRAM-SHA-256$4096:=a=$x:y'];
        yield 'no iterations' => ['SCRAM-SHA-256$0:W22ZaJ0SNY7soEsUEjb6gQ==$x:y'];
    }
}
