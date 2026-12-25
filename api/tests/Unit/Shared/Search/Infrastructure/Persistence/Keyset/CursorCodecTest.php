<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Shared\Search\Infrastructure\Persistence\Keyset;

use Erpify\Shared\Search\Domain\Exception\InvalidCursor;
use Erpify\Shared\Search\Domain\Exception\InvalidCursorCause;
use Erpify\Shared\Search\Infrastructure\Persistence\Keyset\Cursor;
use Erpify\Shared\Search\Infrastructure\Persistence\Keyset\CursorCodec;
use Erpify\Tests\Unit\Shared\Search\Infrastructure\Persistence\Keyset\Mother\CursorMother;
use LengthException;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * What a token carries, discloses and round-trips. Every refusal is {@see CursorCodecRejectionTest}.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.TooManyPublicMethods")
 */
#[CoversClass(CursorCodec::class)]
#[CoversClass(Cursor::class)]
#[CoversClass(InvalidCursor::class)]
#[CoversClass(InvalidCursorCause::class)]
final class CursorCodecTest extends TestCase
{
    private const string SECRET = 'unit-test-secret-key';

    private CursorCodec $codec;

    #[Override]
    protected function setUp(): void
    {
        // No kernel: the secret is passed directly, mirroring the DI binding.
        $this->codec = new CursorCodec(self::SECRET);
    }

    #[Test]
    public function itRoundTripsACursorExactly(): void
    {
        $cursor = CursorMother::create(fingerprint: $this->canonicalFingerprint());

        $decoded = $this->codec->decode(
            $this->codec->encode($cursor),
            $this->canonicalFingerprint(),
            $cursor->direction,
        );

        $this->assertSame($cursor->version, $decoded->version);
        $this->assertSame($cursor->direction, $decoded->direction);
        $this->assertSame($cursor->values, $decoded->values);
        $this->assertSame($cursor->fingerprint, $decoded->fingerprint);
    }

    /**
     * Every shape the position extractors hand over: a scalar of each kind, `null`, a datetime at column
     * precision, an enum's backing value, and text that JSON would otherwise escape.
     */
    #[Test]
    #[DataProvider('provideItRoundTripsEveryBoundaryValueTypeExactlyCases')]
    public function itRoundTripsEveryBoundaryValueTypeExactly(mixed $value): void
    {
        $values = ['sorted' => $value, 'id' => CursorMother::DEFAULT_ID];
        $cursor = CursorMother::create(values: $values, fingerprint: $this->canonicalFingerprint());

        $decoded = $this->codec->decode(
            $this->codec->encode($cursor),
            $this->canonicalFingerprint(),
            $cursor->direction,
        );

        $this->assertSame($values, $decoded->values);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function provideItRoundTripsEveryBoundaryValueTypeExactlyCases(): iterable
    {
        yield 'string' => ['BBVA'];
        yield 'empty string' => [''];
        yield 'email' => ['someone@example.test'];
        yield 'multi-byte text' => ['Señor Ñandú 日本語 😀'];
        yield 'text with slashes and quotes' => ['a/b "c" \d'];
        yield 'control characters' => ["line\nbreak\ttab\x01"];
        yield 'integer' => [42];
        yield 'negative integer' => [-7];
        yield 'float' => [12.5];
        yield 'float with a zero fraction' => [3.0];
        yield 'true' => [true];
        yield 'false' => [false];
        yield 'null' => [null];
        yield 'second-precision datetime' => ['2026-06-10T12:30:45+00:00'];
        yield 'microsecond-precision datetime' => ['2026-06-10T12:30:45.123456+00:00'];
        yield 'enum backing value' => ['DEACTIVATED'];
        // The body is padded with spaces, so a value's own trailing bytes must not be taken for padding.
        yield 'a value ending in spaces' => ['trailing   '];
        yield 'a value ending in a NUL' => ["trailing\x00"];
    }

    #[Test]
    public function itEmitsOneRunOfTheBase64UrlAlphabet(): void
    {
        $this->assertMatchesRegularExpression('/\A[A-Za-z0-9_-]+\z/', $this->codec->encode(CursorMother::create()));
    }

    #[Test]
    public function itMintsADifferentTokenForTheSamePositionEachTime(): void
    {
        $cursor = CursorMother::create(fingerprint: $this->canonicalFingerprint());

        $first = $this->codec->encode($cursor);
        $second = $this->codec->encode($cursor);

        $this->assertNotSame($first, $second);
        $this->assertSame(
            $this->codec->decode($first, $this->canonicalFingerprint(), $cursor->direction)->values,
            $this->codec->decode($second, $this->canonicalFingerprint(), $cursor->direction)->values,
        );
    }

    /**
     * Known-answer vector: the token is a hardcoded LITERAL sealed under a fixed nonce, not re-derived from
     * the production expression. A silent change to the wire format — the key label, the derivation, the
     * cipher, the nonce's position, the base64url variant — stops it opening. Its body is the
     * padded one production seals: 156 bytes of JSON in a 192-byte block.
     * {@see CursorCodecRejectionTest} forges tokens with a helper that copies production, so only this vector
     * pins the bytes on the wire.
     */
    #[Test]
    public function itOpensTheKnownGoldenVector(): void
    {
        $token = 'BwcHBwcHBwcHBwcHBwcHBwcHBwcHBwcHsHdpDh_DfbXPaIfgtPTJmKg8RGcA8OJDcKZF_O'
            . '_lgDm4kLozn0VYlrNyU-3IviKc83BMgOdIpuhr-cWjqjADxs9TEWR4mIf2UAvp4ULtNnlA'
            . 'rXc1kAsF4Kh28nAzKpjRlgVuTIBCLoiJQ7dut4mHLy1hAe-Kntzsq7csxTMyNz84HbQ_AQ'
            . '5LMOavzYnsrjAemI6iGwNbjn30pAOl8OlG1UWW-8LSk6AiQZEK8AQlZznYZg1dPzeyDJq8'
            . 'RXn6pFRcX3ATHegEppl2-p1RsfokmQ';

        $decoded = $this->codec->decode($token, '00000000000000000000000000000000', Cursor::DIRECTION_AFTER);

        $this->assertSame(
            ['createdAt' => '2026-06-10T12:30:45+00:00', 'id' => '0190a0e0-0000-7000-8000-000000000000'],
            $decoded->values,
        );
    }

    /**
     * The body is sealed, not merely signed: no spelling of a boundary value a reader of the URL could
     * reverse appears in the token, and the token is not an encoded JSON document.
     */
    #[Test]
    public function itKeepsThePositionOutOfTheToken(): void
    {
        $email = 'sentinel.person@example.test';
        $token = $this->codec->encode(
            CursorMother::create(values: ['u.email' => $email, 'id' => CursorMother::DEFAULT_ID]),
        );

        foreach ([$email, CursorMother::DEFAULT_ID] as $value) {
            foreach (CursorTokenExposure::spellingsOf($value) as $spelling) {
                $this->assertStringNotContainsString($spelling, $token);
            }
        }

        $this->assertFalse(CursorTokenExposure::readsAsAPosition($token));
    }

    /**
     * The seal hides bytes, not length: without padding a token grows character for character with the sort
     * value, so its length would give that value's away.
     */
    #[Test]
    #[DataProvider('provideItPadsTheBodyToBlocksOfSixtyFourBytesCases')]
    public function itPadsTheBodyToBlocksOfSixtyFourBytes(int $bodyBytes, int $tokenCharacters): void
    {
        $cursor = $this->cursorWithABodyOf($bodyBytes);

        $token = $this->codec->encode($cursor);

        $this->assertSame($tokenCharacters, \strlen($token));
        $this->assertSame(
            $cursor->values,
            $this->codec->decode($token, $cursor->fingerprint, $cursor->direction)->values,
        );
    }

    /**
     * Each side of two block edges: a body up to a block's last byte shares the block's token length, and
     * one byte more takes the next. A body at an exact multiple gains no padding at all.
     *
     * @return iterable<string, array{int, int}>
     */
    public static function provideItPadsTheBodyToBlocksOfSixtyFourBytesCases(): iterable
    {
        yield 'one byte short of two blocks' => [127, 224];
        yield 'exactly two blocks' => [128, 224];
        yield 'one byte into the third block' => [129, 310];
        yield 'one byte short of three blocks' => [191, 310];
        yield 'exactly three blocks' => [192, 310];
        yield 'one byte into the fourth block' => [193, 395];
    }

    /** @SuppressWarnings("PHPMD.DevelopmentCodeFragment") the debug dumper IS the sink under test */
    #[Test]
    public function itKeepsItsKeyOutOfADump(): void
    {
        $key = \hash_hkdf('sha256', self::SECRET, 32, 'erpify.keyset-cursor.xchacha20poly1305');

        $this->assertStringNotContainsString($key, \print_r($this->codec, true));
        $this->assertStringNotContainsString(self::SECRET, \print_r($this->codec, true));
    }

    /**
     * The widest position a sortable column can produce — 255 characters, each at JSON's worst expansion —
     * is minted, and what is minted is accepted back.
     */
    #[Test]
    #[DataProvider('provideItAcceptsBackTheWidestCursorItMintsCases')]
    public function itAcceptsBackTheWidestCursorItMints(string $widest): void
    {
        $values = ['ba.holderNameNormalized' => $widest, 'id' => CursorMother::DEFAULT_ID];
        $cursor = CursorMother::create(values: $values, fingerprint: $this->canonicalFingerprint());

        $encoded = $this->codec->encode($cursor);

        $this->assertLessThanOrEqual(CursorCodec::MAX_ENCODED_LENGTH, \strlen($encoded));
        $this->assertSame(
            $values,
            $this->codec->decode($encoded, $this->canonicalFingerprint(), $cursor->direction)->values,
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideItAcceptsBackTheWidestCursorItMintsCases(): iterable
    {
        yield '255-character email' => [\str_repeat('a', 243) . '@example.test'];
        yield '255 four-byte characters' => [\str_repeat('😀', 255)];
        yield '255 quotes' => [\str_repeat('"', 255)];
        yield '255 control characters' => [\str_repeat("\x01", 255)];
    }

    #[Test]
    public function itRefusesToMintACursorItWouldNotAcceptBack(): void
    {
        $cursor = CursorMother::create(values: ['notes' => \str_repeat('a', 4000), 'id' => CursorMother::DEFAULT_ID]);

        $this->expectException(LengthException::class);

        $this->codec->encode($cursor);
    }

    /**
     * A cursor whose JSON body is exactly `$bytes` long, sized through the sort value.
     */
    private function cursorWithABodyOf(int $bytes): Cursor
    {
        $body = static fn (string $sorted): array => [
            'v' => CursorCodec::CURRENT_VERSION,
            'dir' => Cursor::DIRECTION_AFTER,
            'values' => ['s' => $sorted, 'id' => CursorMother::DEFAULT_ID],
            'fp' => CursorMother::DEFAULT_FINGERPRINT,
        ];
        $sorted = \str_repeat('a', $bytes - \strlen(\json_encode($body(''), JSON_THROW_ON_ERROR)));

        $this->assertSame($bytes, \strlen(\json_encode($body($sorted), JSON_THROW_ON_ERROR)));

        return CursorMother::create(values: $body($sorted)['values']);
    }

    private function canonicalFingerprint(): string
    {
        return CursorMother::DEFAULT_FINGERPRINT;
    }
}
