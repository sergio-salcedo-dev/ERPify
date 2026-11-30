<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Http;

use SensitiveParameter;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Input payload for {@see \Erpify\Iam\Identity\Infrastructure\Controller\UserResetSecondFactorController}.
 *
 * `currentPassword` is the CALLER's own password, and `code` the code of the CALLER's own second factor when it holds
 * one: both re-prove the administrator acting, never the identity whose factor is reset. They carry only
 * {@see ExistingCredential}'s coarse ceilings: a credential being verified is never held to today's policy.
 */
final readonly class ResetSecondFactorRequest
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
