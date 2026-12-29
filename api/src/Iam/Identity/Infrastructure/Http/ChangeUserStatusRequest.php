<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Http;

use Erpify\Iam\Identity\Domain\Enum\PersonStatus;
use SensitiveParameter;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Input payload for {@see \Erpify\Iam\Identity\Infrastructure\Controller\UserPatchStatusController}.
 *
 * Two complementary validation layers, not redundant: the enum type makes `#[StrictRequestPayload]` reject a
 * value outside {@see PersonStatus} as a 422 at the HTTP boundary, and `#[Assert\Choice]` narrows the
 * ADMISSIBLE target to the three the endpoint offers. `INVITED` and `REVOKED` are well-typed and are nothing an
 * administrator sets, so they too are a 422, refused before the domain is touched. What may follow what stays with the
 * account and the membership; the DTO only bounds the target.
 *
 * `currentPassword` is the CALLER's own password, re-proved before the transition. It carries only
 * {@see ExistingCredential}'s coarse ceiling: a credential being verified is never held to today's policy.
 */
final readonly class ChangeUserStatusRequest
{
    public function __construct(
        #[Assert\Choice(choices: [PersonStatus::ACTIVE, PersonStatus::SUSPENDED, PersonStatus::DEACTIVATED])]
        public PersonStatus $status,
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
