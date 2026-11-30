<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Http;

use SensitiveParameter;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Request body for disabling the second factor, mapped through `#[StrictRequestPayload]`. Both members are bounded
 * by {@see ExistingCredential} and by nothing else. `code` — an app code or a recovery code — is optional on the
 * wire like on every re-proof, so a request without it is still answered after the password, with the same
 * `invalid-second-factor-code` a wrong code gets, rather than with a 422 that would answer before the password.
 *
 * `#[SensitiveParameter]`: a stack trace crossing this constructor must not print either credential.
 */
final readonly class DisableTotpFactorRequest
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
