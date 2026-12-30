<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

use Erpify\Shared\Persistence\Application\TimeBound;

/**
 * How long a removal or an erasure asked over HTTP may take. Each holds the lock every act on the people of the
 * organization takes, and the browser gives up on a request after 30 s: whoever is told it failed must not find it
 * done.
 */
final class IrreversibleActLimits
{
    public const int LOCK_MILLISECONDS = 5_000;

    public const int STATEMENT_MILLISECONDS = 10_000;

    /**
     * The whole act, from its first statement to its commit. The proof of the password runs before it and is not in it,
     * so the ten seconds the browser still waits are a margin for that and the answer, and nothing holds them to it.
     */
    public const int WHOLE_MILLISECONDS = 20_000;

    /**
     * What the request is given, past which PHP would end it without an answer. It is more than the act may take, so
     * that the act is what gives up.
     */
    public const int REQUEST_SECONDS = 30;

    private function __construct()
    {
    }

    public static function ofARequest(): TimeBound
    {
        return new TimeBound(self::LOCK_MILLISECONDS, self::STATEMENT_MILLISECONDS, self::WHOLE_MILLISECONDS);
    }
}
