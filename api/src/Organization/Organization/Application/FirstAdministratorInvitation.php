<?php

declare(strict_types=1);

namespace Erpify\Organization\Organization\Application;

use Closure;
use SensitiveParameter;

/**
 * An invitation that is written and whose mail has not left, because a mail cannot be taken back and the transaction
 * that wrote the invitation can.
 */
final readonly class FirstAdministratorInvitation
{
    /**
     * @param Closure(): bool $mail whether the mailer took it
     */
    public function __construct(
        public string $id,
        #[SensitiveParameter]
        private Closure $mail,
    ) {
    }

    /** MUST run with the invitation's organization in context, once it is committed. */
    public function send(): bool
    {
        return ($this->mail)();
    }
}
