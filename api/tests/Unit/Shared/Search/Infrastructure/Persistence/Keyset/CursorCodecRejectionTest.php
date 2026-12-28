<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Shared\Search\Infrastructure\Persistence\Keyset;

use Erpify\Shared\Search\Domain\Exception\InvalidCursor;
use Erpify\Shared\Search\Domain\Exception\InvalidCursorCause;
use Erpify\Shared\Search\Infrastructure\Persistence\Keyset\Cursor;
use Erpify\Shared\Search\Infrastructure\Persistence\Keyset\CursorCodec;
use Erpify\Tests\Unit\Shared\Search\Infrastructure\Persistence\Keyset\Mother\CursorMother;
use LogicException;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Every way a token is refused, and the order the causes are reported in. What a token carries and how it
 * round-trips is {@see CursorCodecTest}.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.TooManyPublicMethods")
 */
#[CoversClass(CursorCodec::class)]
#[CoversClass(Cursor::class)]
#[CoversClass(InvalidCursor::class)]
#[CoversClass(InvalidCursorCause::class)]
final class CursorCodecRejectionTest extends TestCase
{
    private const string SECRET = 'unit-test-secret-key';

    private const int NONCE_AND_TAG_BYTES = 40;

    private CursorCodec $codec;

    #[Override]
    protected function setUp(): void
    {
        // No kernel: the secret is passed directly, mirroring the DI binding.
        $this->codec = new CursorCodec(self::SECRET);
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
                $cut = \substr($encoded, 0, $length);
                $this->codec->decode($cut, $this->canonicalFingerprint(), Cursor::DIRECTION_AFTER);
                $this->fail(\sprintf('A token cut to %d of %d characters was accepted.', $length, $full));
            } catch (InvalidCursor $invalidCursor) {
                $this->assertContains(
                    $invalidCursor->cause,
                    [InvalidCursorCause::Payload, InvalidCursorCause::Signature],
                );
                $this->assertSame(InvalidCursor::TYPE, $invalidCursor->type());
                $this->assertSame([], $invalidCursor->context(), 'The wire context must never reveal the cause.');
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

    #[Test]
    public function itReportsTheSealBeforeTheVersionWhenBothAreInvalid(): void
    {
        // An unknown version would be a version failure, but the broken seal is found first.
        $token = $this->sealed([
            'v' => CursorCodec::CURRENT_VERSION + 1,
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
        $token = $this->sealed([
            'v' => CursorCodec::CURRENT_VERSION + 1,
            'dir' => Cursor::DIRECTION_AFTER,
            'fp' => $this->canonicalFingerprint(),
        ]);

        $this->assertDecodeFailsWith(InvalidCursorCause::Version, $token, $this->canonicalFingerprint());
    }

    #[Test]
    public function itReportsPayloadBeforeFingerprintWhenBothAreInvalid(): void
    {
        // Missing 'fp' (payload) AND a mismatching expected fingerprint: payload wins.
        $token = $this->sealed(['v' => CursorCodec::CURRENT_VERSION, 'dir' => Cursor::DIRECTION_AFTER, 'values' => []]);

        $this->assertDecodeFailsWith(InvalidCursorCause::Payload, $token, 'ffffffffffffffffffffffffffffffff');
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

        $signed = $body . '.' . $signature;

        $this->assertDecodeFailsWith(InvalidCursorCause::Payload, $signed, $this->canonicalFingerprint());
        $this->assertDecodeFailsWith(InvalidCursorCause::Signature, $body, $this->canonicalFingerprint());
    }

    #[Test]
    public function itRejectsACursorWithAnUnknownVersion(): void
    {
        foreach ([1, CursorCodec::CURRENT_VERSION - 1, CursorCodec::CURRENT_VERSION + 1] as $version) {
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
        foreach (['not json', '"text"'] as $body) {
            $token = $this->sealedText($body);

            $this->assertDecodeFailsWith(InvalidCursorCause::Payload, $token, $this->canonicalFingerprint());
        }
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

    /**
     * Both tokens are sealed under the key and hold a well-formed cursor, so the length is the only thing
     * that tells them apart: one character past the cap would open if nothing counted it.
     */
    #[Test]
    public function itAcceptsATokenOfExactlyTheCapAndRejectsTheNextSizeUp(): void
    {
        $json = \json_encode(
            [
                'v' => CursorCodec::CURRENT_VERSION,
                'dir' => Cursor::DIRECTION_AFTER,
                'values' => CursorMother::defaultValues(),
                'fp' => $this->canonicalFingerprint(),
            ],
            JSON_THROW_ON_ERROR,
        );
        // base64url turns three bytes into four characters, and a nonce and a tag ride with the body.
        $bodyAtTheCap = \intdiv(CursorCodec::MAX_ENCODED_LENGTH * 3, 4) - self::NONCE_AND_TAG_BYTES;

        $atTheCap = $this->sealedText(\str_pad($json, $bodyAtTheCap));
        $pastTheCap = $this->sealedText(\str_pad($json, $bodyAtTheCap + 1));

        $this->assertSame(CursorCodec::MAX_ENCODED_LENGTH, \strlen($atTheCap));
        $this->assertGreaterThan(CursorCodec::MAX_ENCODED_LENGTH, \strlen($pastTheCap));
        $this->assertSame(
            CursorMother::defaultValues(),
            $this->codec->decode($atTheCap, $this->canonicalFingerprint(), Cursor::DIRECTION_AFTER)->values,
        );
        $this->assertDecodeFailsWith(InvalidCursorCause::Payload, $pastTheCap, $this->canonicalFingerprint());
    }

    #[Test]
    public function itRefusesAnEmptySecret(): void
    {
        $this->expectException(LogicException::class);

        new CursorCodec('');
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
        $key = \hash_hkdf('sha256', self::SECRET, 32, 'erpify.keyset-cursor.xchacha20poly1305');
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
