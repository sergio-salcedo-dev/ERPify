<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application\Directory;

use SensitiveParameter;

/**
 * What another context may know about one identity in order to show it in a list: who it is, which lifecycle
 * state it is in and which roles it holds. Published with {@see IdentitySummaries}; plain data, so a consumer
 * imports no type of the identity model — the state and the roles travel as the tokens the register puts on
 * the wire (`"ACTIVE"`, `["ADMIN"]`). It never carries the credential, the lockout counters or the avatar.
 */
final readonly class IdentitySummary
{
    /**
     * @param list<string> $roles
     */
    public function __construct(
        public string $userId,
        #[SensitiveParameter]
        public string $email,
        public string $status,
        public array $roles,
    ) {
    }
}
