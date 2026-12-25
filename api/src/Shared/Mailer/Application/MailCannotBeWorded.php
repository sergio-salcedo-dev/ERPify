<?php

declare(strict_types=1);

namespace Erpify\Shared\Mailer\Application;

use RuntimeException;

/** No language of the catalogue holds every phrase of the mail, so there is nothing to send. */
final class MailCannotBeWorded extends RuntimeException
{
    public static function inAnyLanguage(): self
    {
        return new self('The mail catalogue cannot word this mail in any language.');
    }
}
