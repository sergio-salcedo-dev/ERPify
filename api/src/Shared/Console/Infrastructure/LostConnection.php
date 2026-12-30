<?php

declare(strict_types=1);

namespace Erpify\Shared\Console\Infrastructure;

use Doctrine\DBAL\Exception\DriverException;
use Throwable;

/**
 * Whether a command that failed can say that it changed nothing.
 */
final class LostConnection
{
    /** The server did not answer, so a commit it was sent may have been carried out. */
    public static function leftTheOutcomeUnknown(Throwable $failure): bool
    {
        if (!$failure instanceof DriverException) {
            return false;
        }

        $state = (string) $failure->getSQLState();

        return 'HY000' === $state || \str_starts_with($state, '08') || \str_starts_with($state, '57P');
    }
}
