<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Security;

use Erpify\Iam\Identity\Domain\IssuedRecoveryCodes;
use Erpify\Iam\Identity\Domain\RecoveryCodeAlgorithm;
use Override;
use SensitiveParameter;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * {@see RecoveryCodeAlgorithm} over Crockford's base32: twelve characters drawn uniformly from the 32-symbol alphabet
 * (60 bits each), shown as three groups of four (`7KQ2-M9XH-4TVA`).
 *
 * The alphabet leaves out `I`, `L`, `O` and `U`, and what a person types is folded back onto it before anything is
 * compared: case is ignored, every whitespace and dash character is dropped (tabs, non-breaking spaces, line breaks,
 * en and em dashes a phone or a word processor puts in a copied code), `I` and `L` read as `1` and `O` as `0`. A
 * code that does not fold to twelve alphabet characters is not a recovery code at all, so a six-digit authenticator
 * code can never be taken for one.
 *
 * The digest is HMAC-SHA256 under the factor's own secret over a purpose label and the folded code. Sixty bits per
 * code against a budget of ten guesses per fifteen minutes and a persisted lock is far out of reach online, and the
 * key keeps the digests out of reach of a copy of the database alone, so a slow key derivation would add cost to
 * every second step and buy nothing.
 */
#[AsAlias(RecoveryCodeAlgorithm::class)]
final readonly class CrockfordRecoveryCodeAlgorithm implements RecoveryCodeAlgorithm
{
    public const string ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

    public const int CODE_LENGTH = 12;

    private const int GROUP_LENGTH = 4;

    private const string FOLDED_PATTERN = '/^[0-9A-HJKMNP-TV-Z]{12}$/D';

    private const string SEPARATORS = '/[\s\p{Pd}]+/u';

    private const string DIGEST_PURPOSE = "erpify.second-factor.recovery-code.v1\0";

    #[Override]
    public function issue(#[SensitiveParameter] string $factorSecret): IssuedRecoveryCodes
    {
        $folded = [];

        while (\count($folded) < self::CODES_PER_ISSUE) {
            $code = $this->drawn();

            if (!\in_array($code, $folded, true)) {
                $folded[] = $code;
            }
        }

        return new IssuedRecoveryCodes(
            \array_map($this->displayed(...), $folded),
            \array_map(fn (string $code): string => $this->keyedDigest($factorSecret, $code), $folded),
        );
    }

    #[Override]
    public function digest(
        #[SensitiveParameter]
        string $factorSecret,
        #[SensitiveParameter]
        string $code,
    ): ?string {
        // Null when the input is not valid UTF-8, which no recovery code is.
        $joined = \preg_replace(self::SEPARATORS, '', $code);

        if (null === $joined) {
            return null;
        }

        $folded = \strtr(\strtoupper($joined), 'ILO', '110');

        if (1 !== \preg_match(self::FOLDED_PATTERN, $folded)) {
            return null;
        }

        return $this->keyedDigest($factorSecret, $folded);
    }

    private function drawn(): string
    {
        $code = '';

        for ($position = 0; $position < self::CODE_LENGTH; ++$position) {
            $code .= \substr(self::ALPHABET, \random_int(0, \strlen(self::ALPHABET) - 1), 1);
        }

        return $code;
    }

    private function displayed(#[SensitiveParameter] string $folded): string
    {
        return \implode('-', \str_split($folded, self::GROUP_LENGTH));
    }

    private function keyedDigest(
        #[SensitiveParameter]
        string $factorSecret,
        #[SensitiveParameter]
        string $folded,
    ): string {
        return \hash_hmac('sha256', self::DIGEST_PURPOSE . $folded, $factorSecret);
    }
}
