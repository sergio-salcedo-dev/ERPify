<?php

declare(strict_types=1);

namespace Erpify\Shared\Persistence\Infrastructure\Role;

use InvalidArgumentException;
use SensitiveParameter;

/**
 * The role and the password of a connection URL. No message of its own repeats the password.
 */
final readonly class DatabaseCredential
{
    private function __construct(
        public string $role,
        #[SensitiveParameter]
        public string $password,
    ) {
    }

    /**
     * @throws InvalidArgumentException when the URL names no role, or gives it a password that is empty or that the
     *                                  server would normalise before comparing it
     */
    public static function fromUrl(string $variable, #[SensitiveParameter] string $url): self
    {
        $parts = \parse_url($url);
        $role = \rawurldecode(\is_array($parts) ? ($parts['user'] ?? '') : '');
        $password = \rawurldecode(\is_array($parts) ? ($parts['pass'] ?? '') : '');

        if ('' === $role) {
            throw new InvalidArgumentException($variable . ' names no database role.');
        }

        if (1 !== \preg_match('/^[\x21-\x7E]+$/', $password)) {
            throw new InvalidArgumentException(
                $variable . ' must give its role a password of printable ASCII characters without spaces.',
            );
        }

        return new self($role, $password);
    }
}
