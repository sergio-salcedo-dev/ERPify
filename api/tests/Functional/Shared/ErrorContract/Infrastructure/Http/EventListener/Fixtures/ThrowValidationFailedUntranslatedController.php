<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Shared\ErrorContract\Infrastructure\Http\EventListener\Fixtures;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * Test-only controller that throws one violation every language has words for and one no catalogue holds.
 */
final class ThrowValidationFailedUntranslatedController
{
    public function __invoke(): Response
    {
        $constraintViolationList = new ConstraintViolationList();

        $messages = ['name' => 'This value should not be blank.', 'kind' => 'Nobody translated this.'];

        foreach ($messages as $field => $message) {
            $constraintViolationList->add(new ConstraintViolation(
                message: $message,
                messageTemplate: $message,
                parameters: [],
                root: null,
                propertyPath: $field,
                invalidValue: '',
            ));
        }

        throw new ValidationFailedException(value: null, violations: $constraintViolationList);
    }
}
