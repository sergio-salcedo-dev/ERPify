<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Http;

use Erpify\Iam\Identity\Domain\Email;
use SensitiveParameter;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Request body for the forgot-password endpoint. A blank or malformed email is a 422 at mapping time — a
 * format error, orthogonal to whether the address belongs to an account, so it leaks no existence. A
 * well-formed but unknown email passes validation and reaches the uniform use case.
 *
 * The rules run in sequence so that the length bounds what the e-mail parser reads: it takes time proportional to the
 * value, and anybody may post a body of the size the edge admits.
 */
final readonly class ForgotPasswordRequest
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Sequentially([
            new Assert\Length(max: 255),
            new Assert\Regex(
                pattern: Email::LINE_BREAK_OR_CONTROL,
                message: 'This value is not a valid email address.',
                match: false,
            ),
            new Assert\Email(mode: Assert\Email::VALIDATION_MODE_STRICT),
        ])]
        #[SensitiveParameter]
        public string $email = '',
    ) {
    }
}
