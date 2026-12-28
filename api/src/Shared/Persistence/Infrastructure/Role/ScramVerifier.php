<?php

declare(strict_types=1);

namespace Erpify\Shared\Persistence\Infrastructure\Role;

use SensitiveParameter;

/**
 * What PostgreSQL stores instead of a password under `scram-sha-256` (RFC 5802, RFC 7677). Computed here, the
 * statement that sets a role's password carries this and never the password, which would otherwise reach the server's
 * log with the statement.
 */
final readonly class ScramVerifier
{
    private const int ITERATIONS = 4096;

    private const int SALT_BYTES = 16;

    private const string FORMAT = '/^SCRAM-SHA-256\$(?<iterations>[1-9]\d*):(?<salt>[A-Za-z0-9+\/=]+)\$/';

    public static function of(#[SensitiveParameter] string $password): string
    {
        return self::compute($password, \random_bytes(self::SALT_BYTES), self::ITERATIONS);
    }

    public static function matches(string $verifier, #[SensitiveParameter] string $password): bool
    {
        if (1 !== \preg_match(self::FORMAT, $verifier, $parts)) {
            return false;
        }

        $salt = \base64_decode($parts['salt'], true);

        return false !== $salt
            && \hash_equals($verifier, self::compute($password, $salt, \max(1, (int) $parts['iterations'])));
    }

    /**
     * @param positive-int $iterations
     */
    private static function compute(#[SensitiveParameter] string $password, string $salt, int $iterations): string
    {
        $salted = \hash_pbkdf2('sha256', $password, $salt, $iterations, 32, true);
        $stored = \hash('sha256', \hash_hmac('sha256', 'Client Key', $salted, true), true);
        $server = \hash_hmac('sha256', 'Server Key', $salted, true);

        return \sprintf(
            'SCRAM-SHA-256$%d:%s$%s:%s',
            $iterations,
            \base64_encode($salt),
            \base64_encode($stored),
            \base64_encode($server),
        );
    }
}
