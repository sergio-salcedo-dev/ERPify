<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

/**
 * Which of its two ends a removal from an organization came to. It says whether the person works elsewhere, so it is
 * for the operator of the host, who acts for every organization, and never for an administrator of one.
 */
enum RemovalEnd
{
    public function erasedTheAccount(): bool
    {
        return self::ACCOUNT_ERASED === $this;
    }
    case ACCOUNT_KEPT;

    case ACCOUNT_ERASED;
}
