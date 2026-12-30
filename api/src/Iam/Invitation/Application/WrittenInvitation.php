<?php

declare(strict_types=1);

namespace Erpify\Iam\Invitation\Application;

use SensitiveParameter;

/**
 * An invitation that is written and whose mail has not left, with what the mail needs: where it goes and the raw accept
 * token, which nothing stores.
 */
final readonly class WrittenInvitation
{
    public function __construct(
        public string $id,
        #[SensitiveParameter]
        public string $address,
        #[SensitiveParameter]
        public string $acceptToken,
    ) {
    }
}
