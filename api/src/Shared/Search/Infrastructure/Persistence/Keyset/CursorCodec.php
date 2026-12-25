<?php

declare(strict_types=1);

namespace Erpify\Shared\Search\Infrastructure\Persistence\Keyset;

use Erpify\Shared\Search\Application\Http\SearchQuery;
use Erpify\Shared\Search\Domain\Exception\InvalidCursor;
use JsonException;
use LengthException;
use LogicException;
use SensitiveParameter;
use SodiumException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Seals and opens keyset cursors. Wire format:
 *
 *   `base64url(nonce ‖ XChaCha20-Poly1305(json{v, dir, values, fp}))` — one opaque run of the base64url
 *   alphabet, no separator, no padding.
 *
 * The body is ENCRYPTED, not only authenticated: `values` is the boundary row's sort values and its id, and a
 * cursor travels in a query string — the per-error log line, the router's own log line, an error tracker,
 * a direct API consumer's history or proxy — where nothing erases it. A list sorted by a personal column would
 * otherwise publish that column, one row a page, to every reader of a URL. The AEAD tag is what guards
 * integrity; no separate signature exists. The body is padded to a block before it is sealed, so a token's
 * length gives away a size bucket and not the sort value's length.
 *
 * The key is derived from the application secret with HKDF-SHA256 under a label of this codec's own, so the
 * bytes that seal a cursor seal nothing else. The label names the purpose and not the format version: every
 * version shares the key, so a token of another one still opens and is refused by its `v`. The nonce is 192
 * random bits a token, which needs no counter and no state: two cursors for one position are different
 * strings.
 *
 * Decoding validates in the intrinsic-first order:
 *   length → encoding → seal → version → payload → fingerprint.
 * The length cap is enforced BEFORE any cryptographic work (never process an unbounded input) and again on
 * ENCODE, so a cursor this codec mints is always one it accepts: a position too large to carry fails where it
 * is minted, never on the follow-up request. The fingerprint check is a deferred integrity hook: the caller
 * passes the expected fingerprint as a plain string and the codec compares — it never knows the query it binds
 * to. Each {@see KeysetSource} derives its own fingerprint.
 *
 * The `dir` field is an integrity binding: compared against the expected direction, never consulted to decide
 * navigation. A mismatch is a payload-integrity failure.
 */
final readonly class CursorCodec
{
    public const int CURRENT_VERSION = 2;

    /**
     * Max wire length, accepted and minted — the one number the request mapping also holds
     * ({@see SearchQuery::MAX_CURSOR_LENGTH}), so a longer token is refused there as a validation failure
     * before it reaches this codec. Sized from the largest position a sortable column can produce:
     * one 255-character sort value at JSON's worst expansion (six bytes for a control character, against at
     * most four for an unescaped multi-byte one) is 1530 bytes; the UUID tie-break, the two column names, the
     * fingerprint and the JSON framing add under 200; padding rounds that up to a block; the nonce and tag add
     * 40; base64url turns three bytes into four. That is about 2360 characters, held here with headroom for a
     * longer column name.
     */
    public const int MAX_ENCODED_LENGTH = SearchQuery::MAX_CURSOR_LENGTH;

    /** The HKDF `info` label: the purpose this key serves. */
    private const string KEY_LABEL = 'erpify.keyset-cursor.xchacha20poly1305';

    private const int NONCE_LENGTH = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;

    private const int TAG_LENGTH = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_ABYTES;

    /** The sealed body is padded to a multiple of this many bytes. */
    private const int PADDING_BLOCK = 64;

    private const int JSON_FLAGS = JSON_THROW_ON_ERROR
        | JSON_UNESCAPED_UNICODE
        | JSON_UNESCAPED_SLASHES
        | JSON_PRESERVE_ZERO_FRACTION;

    private string $key;

    public function __construct(
        #[Autowire(param: 'kernel.secret')]
        #[SensitiveParameter]
        string $secret,
    ) {
        if ('' === $secret) {
            throw new LogicException('A keyset cursor cannot be sealed under an empty application secret.');
        }

        $this->key = \hash_hkdf(
            'sha256',
            $secret,
            SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES,
            self::KEY_LABEL,
        );
    }

    /**
     * Keeps the key out of a dump of the service.
     *
     * @return array{}
     */
    public function __debugInfo(): array
    {
        return [];
    }

    /**
     * @throws LengthException when the position is too large to carry: a sortable column wider than
     *                         {@see self::MAX_ENCODED_LENGTH} budgets for, which is a defect of the mapping
     */
    public function encode(Cursor $cursor): string
    {
        // Property ⇄ wire-key mapping lives here: the JSON keys are the pinned short forms
        // (v/dir/values/fp), the Cursor properties are descriptive.
        $json = \json_encode(
            [
                'v' => $cursor->version,
                'dir' => $cursor->direction,
                'values' => $cursor->values,
                'fp' => $cursor->fingerprint,
            ],
            self::JSON_FLAGS,
        );

        // An AEAD hides a body's bytes and not its length, which tracks the sort value's. Trailing spaces —
        // insignificant to the JSON parser — round it up to a block, so a token's length names a bucket.
        $blocks = \intdiv(\strlen($json) + self::PADDING_BLOCK - 1, self::PADDING_BLOCK);
        $padded = \str_pad($json, $blocks * self::PADDING_BLOCK);

        $nonce = \random_bytes(self::NONCE_LENGTH);
        $sealed = \sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($padded, '', $nonce, $this->key);
        $encoded = \sodium_bin2base64($nonce . $sealed, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);

        if (\strlen($encoded) > self::MAX_ENCODED_LENGTH) {
            throw new LengthException(\sprintf(
                'A keyset cursor of %d characters exceeds the %d this codec accepts back.',
                \strlen($encoded),
                self::MAX_ENCODED_LENGTH,
            ));
        }

        return $encoded;
    }

    public function decode(string $encoded, string $expectedFingerprint, string $expectedDir): Cursor
    {
        $payload = $this->decodePayload($this->open($encoded));

        // Version first: a cursor that does not carry our version marker is an
        // unsupported version, reported before its structure is scrutinised.
        if (self::CURRENT_VERSION !== ($payload['v'] ?? null)) {
            throw InvalidCursor::version();
        }

        $dir = $payload['dir'] ?? null;
        $values = $payload['values'] ?? null;
        $fp = $payload['fp'] ?? null;

        if (!\is_string($dir) || !\is_array($values) || !\is_string($fp)) {
            throw InvalidCursor::payload();
        }

        // `dir` is an integrity binding — compared, never used to decide navigation.
        if (!\hash_equals($expectedDir, $dir)) {
            throw InvalidCursor::payload();
        }

        // Fingerprint is the only extrinsic check — always last.
        if (!\hash_equals($expectedFingerprint, $fp)) {
            throw InvalidCursor::fingerprint();
        }

        /** @var array<string, mixed> $values */
        return new Cursor(self::CURRENT_VERSION, $dir, $values, $fp);
    }

    /**
     * Length cap → base64url → AEAD. Returns the plaintext body or throws: no payload byte is parsed until
     * the seal is proven, so a forged cursor never reaches the JSON parser.
     *
     * Over-length, an alphabet the encoding does not use and a token too short to hold a nonce and a tag are
     * intrinsic FORMAT failures — there is no sealed body to open yet — and map to `payload`. A token of the
     * right shape that does not open under this key is a `signature` failure: it was tampered with or
     * minted under another secret. A token of another format version opens and is refused by its `v`, as
     * `version`. The four causes
     * (signature|version|payload|fingerprint) are the `invalid_cursor_count{cause}` label set.
     */
    private function open(string $encoded): string
    {
        if (\strlen($encoded) > self::MAX_ENCODED_LENGTH) {
            throw InvalidCursor::payload();
        }

        try {
            $raw = \sodium_base642bin($encoded, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
        } catch (SodiumException $sodiumException) {
            throw InvalidCursor::payload($sodiumException);
        }

        if (\strlen($raw) < self::NONCE_LENGTH + self::TAG_LENGTH) {
            throw InvalidCursor::payload();
        }

        $json = \sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
            \substr($raw, self::NONCE_LENGTH),
            '',
            \substr($raw, 0, self::NONCE_LENGTH),
            $this->key,
        );

        if (false === $json) {
            throw InvalidCursor::signature();
        }

        return $json;
    }

    /**
     * Parses the opened body to its raw payload map. Only JSON structural failures are caught here
     * (→ payload): a body that will not parse cannot have its version read. Field-level validation lives in
     * {@see decode} so it runs in the intrinsic-first order.
     *
     * @return array<array-key, mixed>
     */
    private function decodePayload(string $json): array
    {
        try {
            $payload = \json_decode($json, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException $jsonException) {
            throw InvalidCursor::payload($jsonException);
        }

        if (!\is_array($payload)) {
            throw InvalidCursor::payload();
        }

        return $payload;
    }
}
