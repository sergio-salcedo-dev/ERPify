<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application\Directory;

use SensitiveParameter;

/**
 * What another context may know about one identity in order to show it in a list: who it is and which
 * state its account is in. Published with {@see IdentitySummaries}; plain data, so a consumer
 * imports no type of the identity model — the state travels as the token the register puts on
 * the wire (`"ACTIVE"`). It says nothing of what the person may do, which is each organization's to answer. It never
 * carries the credential, the lockout counters or the avatar.
 */
final readonly class IdentitySummary
{
    public function __construct(
        public string $userId,
        #[SensitiveParameter]
        public string $email,
        public string $status,
    ) {
    }
}
