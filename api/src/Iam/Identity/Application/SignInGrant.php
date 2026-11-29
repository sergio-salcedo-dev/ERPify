<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

use SensitiveParameter;

/**
 * What a flow that replaced a credential hands its HTTP adapter so the device can be signed back in: the identity's
 * canonical email and what the second step concluded for this request. Primitives and a statement, so the adapter
 * never handles the identity aggregate.
 */
final readonly class SignInGrant
{
    public function __construct(
        #[SensitiveParameter]
        public string $email,
        public SecondStep $secondStep,
    ) {
    }
}
