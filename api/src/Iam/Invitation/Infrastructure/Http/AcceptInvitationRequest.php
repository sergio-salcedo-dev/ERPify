<?php

declare(strict_types=1);

namespace Erpify\Iam\Invitation\Infrastructure\Http;

use Erpify\Iam\Identity\Infrastructure\Http\ExistingCredential;
use Erpify\Shared\Validation\Infrastructure\PasswordPolicy;
use SensitiveParameter;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Request payload for {@see AcceptInvitationController}, mapped from the JSON body via `#[StrictRequestPayload]`
 * (a failure to satisfy these constraints is answered 422 `validation-failed` before the use case runs). The
 * `#[Assert]` attributes are passive validation metadata. The opaque `<invitationId>.<secret>` token is only
 * shape-capped here — its eligibility is the domain's call, uniformly opaque across the five dead-token cases.
 *
 * It carries one of two things: the `password` somebody without an account sets, held to {@see PasswordPolicy} as on
 * the change and reset surfaces, or the `currentPassword` of the account the address already has, with the `code` of
 * its second factor when it holds one, bounded by {@see ExistingCredential}. Both at once is refused, because a request
 * that would work either way would say by its result which of the two the address needed.
 */
final readonly class AcceptInvitationRequest
{
    public function __construct(
        #[SensitiveParameter]
        #[Assert\NotBlank(message: 'The token is required.')]
        #[Assert\Length(max: 512, maxMessage: 'The token is malformed.')]
        public string $token = '',
        #[SensitiveParameter]
        #[PasswordPolicy]
        public ?string $password = null,
        #[SensitiveParameter]
        #[Assert\NotBlank(message: 'The current password is required.', allowNull: true)]
        #[Assert\Length(max: ExistingCredential::LENGTH_CEILING)]
        public ?string $currentPassword = null,
        #[SensitiveParameter]
        #[Assert\Length(max: ExistingCredential::SECOND_FACTOR_CODE_LENGTH_CEILING)]
        public ?string $code = null,
    ) {
    }

    /**
     * Sending neither is a fault of the whole body, because no member is owed by itself.
     */
    #[Assert\Callback]
    public function carriesExactlyOnePassword(ExecutionContextInterface $context): void
    {
        if (null === $this->currentPassword && null === $this->password) {
            $context->buildViolation('A password is required.')->addViolation();
        }

        if (null === $this->currentPassword && '' === $this->password) {
            $context->buildViolation('A password is required.')->atPath('password')->addViolation();
        }

        if (null !== $this->currentPassword && null !== $this->password) {
            $context->buildViolation('Send a new password or the current one, not both.')
                ->atPath('currentPassword')
                ->addViolation()
            ;
        }
    }
}
