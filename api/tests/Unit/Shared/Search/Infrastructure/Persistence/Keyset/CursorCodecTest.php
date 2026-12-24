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
        yield 'text with slashes and quotes' => ['a/b "c" \\d'];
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
     * cipher, the nonce's position, the base64url variant — stops it opening. The other tests forge tokens
     * with {@see sealed}, which copies production, so only this vector pins the bytes on the wire.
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
        $token = $this->codec->encode(CursorMother::create(values: ['u.email' => $email, 'id' => CursorMother::DEFAULT_ID]));

        foreach ([$email, CursorMother::DEFAULT_ID] as $value) {
            foreach (CursorTokenExposure::spellingsOf($value) as $spelling) {
                $this->assertStringNotContainsString($spelling, $token);
            }
        }

        $this->assertFalse(CursorTokenExposure::readsAsAPosition($token));
    }

    #[Test]
    public function itRejectsATokenWithAnySingleBitFlipped(): void
    {
        $encoded = $this->codec->encode(CursorMother::create(fingerprint: $this->canonicalFingerprint()));
        $raw = \sodium_base642bin($encoded, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);

        // Every byte of every region: the nonce, the ciphertext and the tag.
        for ($offset = 0, $length = \strlen($raw); $offset < $length; ++$offset) {
            $tampered = $raw;
            $tampered[$offset] = \chr(\ord($raw[$offset]) ^ 0x01);

            $this->assertDecodeFailsWith(
                InvalidCursorCause::Signature,
                \sodium_bin2base64($tampered, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING),
                $this->canonicalFingerprint(),
            );
        }
    }

    #[Test]
    public function itRejectsEveryTruncationOfAToken(): void
    {
        $encoded = $this->codec->encode(CursorMother::create(fingerprint: $this->canonicalFingerprint()));

        for ($length = 0, $full = \strlen($encoded); $length < $full; ++$length) {
            try {
                $this->codec->decode(\substr($encoded, 0, $length), $this->canonicalFingerprint(), Cursor::DIRECTION_AFTER);
                $this->fail(\sprintf('A token cut to %d of %d characters was accepted.', $length, $full));
            } catch (InvalidCursor $invalidCursor) {
                $this->assertContains(
                    $invalidCursor->cause,
                    [InvalidCursorCause::Payload, InvalidCursorCause::Signature],
                );
            }
        }
    }

    #[Test]
    public function itRejectsAnEmptyToken(): void
    {
        $this->assertDecodeFailsWith(InvalidCursorCause::Payload, '', $this->canonicalFingerprint());
    }

    #[Test]
    public function itRejectsATokenSealedUnderAnotherSecret(): void
    {
        $foreign = (new CursorCodec('another-deployment-secret'))->encode(
            CursorMother::create(fingerprint: $this->canonicalFingerprint()),
        );

        $this->assertDecodeFailsWith(InvalidCursorCause::Signature, $foreign, $this->canonicalFingerprint());
    }

    /**
     * A token of the retired signed-plaintext format — `base64url(json).hmac` under the same secret — is
     * refused before anything reads it: its separator is outside the alphabet, and without it nothing opens.
     */
    #[Test]
    public function itNeverReadsATokenOfTheSignedPlaintextFormat(): void
    {
        $body = \sodium_bin2base64(
            \json_encode(
                [
                    'v' => 1,
                    'dir' => Cursor::DIRECTION_AFTER,
                    'values' => CursorMother::defaultValues(),
                    'fp' => $this->canonicalFingerprint(),
                ],
                JSON_THROW_ON_ERROR,
            ),
            SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING,
        );
        $signature = \substr(\hash_hmac('sha256', $body, self::SECRET), 0, 32);

        $this->assertDecodeFailsWith(InvalidCursorCause::Payload, $body . '.' . $signature, $this->canonicalFingerprint());
        $this->assertDecodeFailsWith(InvalidCursorCause::Signature, $body, $this->canonicalFingerprint());
    }

    #[Test]
    public function itRejectsACursorWithAnUnknownVersion(): void
    {
        foreach ([1, 3] as $version) {
            $token = $this->sealed([
                'v' => $version,
                'dir' => Cursor::DIRECTION_AFTER,
                'values' => [],
                'fp' => $this->canonicalFingerprint(),
            ]);

            $this->assertDecodeFailsWith(InvalidCursorCause::Version, $token, $this->canonicalFingerprint());
        }
    }

    #[Test]
    public function itRejectsACursorWithACorruptPayload(): void
    {
        // Sealed under the key and of the current version, but the 'values' key is missing.
        $token = $this->sealed([
            'v' => CursorCodec::CURRENT_VERSION,
            'dir' => Cursor::DIRECTION_AFTER,
            'fp' => $this->canonicalFingerprint(),
        ]);

        $this->assertDecodeFailsWith(InvalidCursorCause::Payload, $token, $this->canonicalFingerprint());
    }

    #[Test]
    public function itRejectsASealedBodyThatIsNotAJsonObject(): void
    {
        $this->assertDecodeFailsWith(InvalidCursorCause::Payload, $this->sealedText('not json'), $this->canonicalFingerprint());
        $this->assertDecodeFailsWith(InvalidCursorCause::Payload, $this->sealedText('"text"'), $this->canonicalFingerprint());
    }

    #[Test]
    public function itRejectsACursorWhoseFingerprintDoesNotMatch(): void
    {
        $encoded = $this->codec->encode(CursorMother::create(fingerprint: $this->canonicalFingerprint()));

        $this->assertDecodeFailsWith(InvalidCursorCause::Fingerprint, $encoded, 'ffffffffffffffffffffffffffffffff');
    }

    #[Test]
    public function itRejectsACursorWhoseDirectionBindingDoesNotMatch(): void
    {
        $encoded = $this->codec->encode(
            CursorMother::create(direction: Cursor::DIRECTION_AFTER, fingerprint: $this->canonicalFingerprint()),
        );

        // A direction mismatch is a payload-integrity failure, never a navigation decision.
        $this->assertDecodeFailsWith(
            InvalidCursorCause::Payload,
            $encoded,
            $this->canonicalFingerprint(),
            Cursor::DIRECTION_BEFORE,
        );
    }

    #[Test]
    public function itRejectsAnOverLengthCursorBeforeAnyCryptographicWork(): void
    {
        $overLength = \str_repeat('A', CursorCodec::MAX_ENCODED_LENGTH + 1);

        $this->assertDecodeFailsWith(InvalidCursorCause::Payload, $overLength, $this->canonicalFingerprint());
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

    #[Test]
    public function itReportsTheSealBeforeTheVersionWhenBothAreInvalid(): void
    {
        // An unknown version would be a version failure, but the broken seal is found first.
        $token = $this->sealed([
            'v' => 3,
            'dir' => Cursor::DIRECTION_AFTER,
            'values' => [],
            'fp' => $this->canonicalFingerprint(),
        ]);
        $tampered = \substr($token, 0, -1) . (\str_ends_with($token, 'A') ? 'Q' : 'A');

        $this->assertDecodeFailsWith(InvalidCursorCause::Signature, $tampered, $this->canonicalFingerprint());
    }

    #[Test]
    public function itReportsVersionBeforePayloadWhenBothAreInvalid(): void
    {
        // Missing 'values' (payload) AND an unknown version: version wins.
        $token = $this->sealed(['v' => 3, 'dir' => Cursor::DIRECTION_AFTER, 'fp' => $this->canonicalFingerprint()]);

        $this->assertDecodeFailsWith(InvalidCursorCause::Version, $token, $this->canonicalFingerprint());
    }

    #[Test]
    public function itReportsPayloadBeforeFingerprintWhenBothAreInvalid(): void
    {
        // Missing 'fp' (payload) AND a mismatching expected fingerprint: payload wins.
        $token = $this->sealed(['v' => CursorCodec::CURRENT_VERSION, 'dir' => Cursor::DIRECTION_AFTER, 'values' => []]);

        $this->assertDecodeFailsWith(InvalidCursorCause::Payload, $token, 'ffffffffffffffffffffffffffffffff');
    }

    private function assertDecodeFailsWith(
        InvalidCursorCause $expected,
        string $encoded,
        string $expectedFingerprint,
        string $expectedDir = Cursor::DIRECTION_AFTER,
    ): void {
        try {
            $this->codec->decode($encoded, $expectedFingerprint, $expectedDir);
            $this->fail('Expected InvalidCursor to be thrown.');
        } catch (InvalidCursor $invalidCursor) {
            $this->assertSame($expected, $invalidCursor->cause);
            $this->assertSame(InvalidCursor::TYPE, $invalidCursor->type());
            $this->assertSame([], $invalidCursor->context(), 'The wire context must never reveal the cause.');
        }
    }

    /**
     * Seals an arbitrary (possibly malformed) payload under the test secret, the way production does — lets
     * each cause be isolated behind a seal that opens.
     *
     * @param array<string, mixed> $payload
     */
    private function sealed(array $payload): string
    {
        return $this->sealedText(\json_encode($payload, JSON_THROW_ON_ERROR));
    }

    private function sealedText(string $body): string
    {
        $key = \hash_hkdf('sha256', self::SECRET, 32, 'erpify.keyset-cursor.v2.xchacha20poly1305');
        $nonce = \random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);

        return \sodium_bin2base64(
            $nonce . \sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($body, '', $nonce, $key),
            SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING,
        );
    }

    private function canonicalFingerprint(): string
    {
        return CursorMother::DEFAULT_FINGERPRINT;
    }
}
