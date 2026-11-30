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
 *
 * `confirmLockedFactor` is the caller's explicit confirmation that the target's factor is hard-locked and is to be
 * reset all the same (owner, 2026-11-30); without it a locked factor answers 409
 * `second-factor-locked-confirmation-required` and nothing changes. It is ignored for a factor that is not locked.
 */
final readonly class ResetSecondFactorRequest
{
    /**
     * @SuppressWarnings("PHPMD.BooleanArgumentFlag") a wire field: the caller's explicit yes, absent meaning no
     */
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Length(max: ExistingCredential::LENGTH_CEILING)]
        #[SensitiveParameter]
        public string $currentPassword = '',
        #[Assert\Length(max: ExistingCredential::SECOND_FACTOR_CODE_LENGTH_CEILING)]
        #[SensitiveParameter]
        public ?string $code = null,
        public bool $confirmLockedFactor = false,
    ) {
    }
}
