<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

use Erpify\Iam\Identity\Domain\HashedPassword;
use SensitiveParameter;

/**
 * What the second step concluded about one identity, handed to the one place that signs a device in: either the
 * identity holds no enabled factor, so there was nothing to ask, or a code from its factor was accepted for this
 * request.
 *
 * It is a statement, not a capability check: the device re-login refuses an identity whose factor turns out to be
 * enabled behind a "not required" statement, and the login gate refuses a statement about another identity. What it
 * buys is that every path reaching the re-login has to say which of the two it is and about whom, so a new caller
 * cannot sign a device in without having asked.
 *
 * It also carries the password the request rests on ({@see behind()}), which everybody who acts on it compares with the
 * stored one under the identity's row lock.
 */
final readonly class SecondStep
{
    private function __construct(
        public string $userId,
        public bool $codeAccepted,
        public ?HashedPassword $password = null,
    ) {
    }

    /** The identity holds no enabled factor: there was no second step to take. */
    public static function notRequired(string $userId): self
    {
        return new self(\strtolower($userId), false);
    }

    /** A code from the identity's enabled factor was accepted, and counted as such, for this request. */
    public static function accepted(string $userId): self
    {
        return new self(\strtolower($userId), true);
    }

    /**
     * The same conclusion, of a request that proved this password or has just set it. Whoever acts on the statement
     * afterwards does it for that password alone: one that replaced it meanwhile has ended what the request began.
     */
    public function behind(#[SensitiveParameter] HashedPassword $password): self
    {
        return new self($this->userId, $this->codeAccepted, $password);
    }

    public function concerns(string $userId): bool
    {
        return \strtolower($userId) === $this->userId;
    }
}
