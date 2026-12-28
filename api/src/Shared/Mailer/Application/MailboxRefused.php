<?php

declare(strict_types=1);

namespace Erpify\Shared\Mailer\Application;

use RuntimeException;
use Throwable;

/**
 * This mail did not go out because of the mailbox it was for, and one for another mailbox still may. Any other failure
 * of a send says nothing about the next one: the server may be unreachable, and asking again costs another timeout.
 */
final class MailboxRefused extends RuntimeException
{
    /** The failure is chained, so whoever raises this answers for it naming no address. */
    public static function because(Throwable $failure): self
    {
        return new self($failure->getMessage(), (int) $failure->getCode(), $failure);
    }
}
