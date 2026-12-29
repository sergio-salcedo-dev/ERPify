<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Http;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Input payload for {@see \Erpify\Iam\Identity\Infrastructure\Controller\SwitchOrganizationController}: one of the
 * caller's own memberships, as `GET /me` lists them.
 */
final readonly class SwitchOrganizationRequest
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Uuid]
        public string $membershipId,
    ) {
    }
}
