<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Http;

use SensitiveParameter;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Request body for issuing recovery codes, mapped through `#[StrictRequestPayload]`: the current password, and the
 * code of the enabled factor beside it (an app code or a recovery code), both bounded by {@see ExistingCredential}
 * and by nothing else.
 *
 * `#[SensitiveParameter]`: a stack trace crossing this constructor must not print either credential.
 */
final readonly class GenerateRecoveryCodesRequest
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Length(max: ExistingCredential::LENGTH_CEILING)]
        #[SensitiveParameter]
        public string $currentPassword = '',
        #[Assert\Length(max: ExistingCredential::SECOND_FACTOR_CODE_LENGTH_CEILING)]
        #[SensitiveParameter]
        public ?string $code = null,
    ) {
    }
}
