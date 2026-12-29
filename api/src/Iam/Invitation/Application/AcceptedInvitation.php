<?php

declare(strict_types=1);

namespace Erpify\Iam\Invitation\Application;

use Erpify\Iam\Identity\Application\SecondStep;
use SensitiveParameter;

/**
 * What the caller needs to sign the device in once an invitation was accepted ({@see AcceptInvitation}): who joined, by
 * their canonical address, which organization, and what their second step concluded. Primitives, so the HTTP adapter
 * never handles the identity aggregate across the context boundary.
 */
final readonly class AcceptedInvitation
{
    public function __construct(
        #[SensitiveParameter]
        public string $email,
        public string $organizationId,
        public SecondStep $secondStep,
    ) {
    }
}
