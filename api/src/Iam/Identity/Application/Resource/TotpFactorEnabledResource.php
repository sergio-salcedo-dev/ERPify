<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application\Resource;

use SensitiveParameter;

/**
 * Wire contract of a confirmed enrolment (`POST /me/second-factor/totp/confirm`): when the factor took effect, and
 * the recovery codes the activation issued — shown in this one response and never again, since only their digests
 * are kept. It carries nothing about the secret.
 */
final readonly class TotpFactorEnabledResource
{
    /**
     * @param list<string> $recoveryCodes
     */
    public function __construct(
        public string $enabledAt,
        #[SensitiveParameter]
        public array $recoveryCodes,
    ) {
    }
}
