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
     * cipher, the nonce's position, the base64url variant — stops it opening.
     * {@see CursorCodecRejectionTest} forges tokens with a helper that copies production, so only this vector
     * pins the bytes on the wire.
     */
    #[Test]
    public function itOpensTheKnownGoldenVector(): void
    {
        $token = 'BwcHBwcHBwcHBwcHBwcHBwcHBwcHBwcHAXTMqWuaqO_7dX7Recwu4U9GhrbL3TQx_e7EE6'
            . '6Igu3bzpot1iwNFxzzjXPNLqyWdW4G1dPjM6VUuFrvm7lBaqqROrvlNNg45q7rYnuh3P4b'
            . '-CsQcn3LcJpsuULBfsSLDmbOuNByh400csKI-jUyBIfq7e0AWpM2MsgTPOHcrmvGFr3TXH'
            . '-Yf_2WNDlhuNY0U88ZZlVjIS3XxLUf0Zt8bdE5HfyrGUZvgaOcrQ';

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
    public function itMintsTokensOfOneLengthForPositionsOfNearbySizes(): void
    {
        $lengths = [];

        foreach ([6, 12, 19, 27, 33] as $localPart) {
            $values = ['u.email' => \str_repeat('a', $localPart) . '@example.test', 'id' => CursorMother::DEFAULT_ID];
            $lengths[] = \strlen($this->codec->encode(CursorMother::create(values: $values)));
        }

        $this->assertCount(1, \array_unique($lengths));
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

    private function canonicalFingerprint(): string
    {
        return CursorMother::DEFAULT_FINGERPRINT;
    }
}
