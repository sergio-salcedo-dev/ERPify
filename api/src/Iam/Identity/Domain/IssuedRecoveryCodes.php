<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Domain;

use SensitiveParameter;

/**
 * One issue of recovery codes, as {@see RecoveryCodeAlgorithm::issue()} draws it: the codes in the form their owner
 * reads, for the one response that shows them, and their digests in the same order, for the factor row. The codes
 * are never persisted; whoever holds this value shows them once and forgets them.
 */
final readonly class IssuedRecoveryCodes
{
    /**
     * @param list<string> $codes   the codes as their owner reads and types them
     * @param list<string> $digests the digest of each code, the only form the factor row keeps
     */
    public function __construct(
        #[SensitiveParameter]
        public array $codes,
        public array $digests,
    ) {
    }
}
