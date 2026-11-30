<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application\Resource;

use SensitiveParameter;

/**
 * Wire contract of a recovery-code issue (`POST /me/second-factor/recovery-codes`): the ten codes in the form their
 * owner reads them. This response is the only place they are ever legible; the factor row keeps their digests, and
 * every code of an earlier issue has stopped working.
 */
final readonly class RecoveryCodesResource
{
    /**
     * @param list<string> $recoveryCodes
     */
    public function __construct(
        #[SensitiveParameter]
        public array $recoveryCodes,
    ) {
    }
}
