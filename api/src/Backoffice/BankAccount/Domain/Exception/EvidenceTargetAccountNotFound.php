<?php

declare(strict_types=1);

namespace Erpify\Backoffice\BankAccount\Domain\Exception;

use Erpify\Shared\ErrorContract\Domain\Exception\DomainException;
use Erpify\Shared\ErrorContract\Domain\Exception\InvariantViolation;

/**
 * The account named in a move's body does not exist. A 422 rather than the route's 404: the resource the route
 * names was found, and it is the body that names nothing.
 */
final class EvidenceTargetAccountNotFound extends DomainException implements InvariantViolation
{
    public static function withId(string $bankAccountId): self
    {
        return new self(
            type: 'bank-account-evidence-target-not-found',
            title: 'The bank account to move the evidence to does not exist.',
            context: ['bankAccountId' => $bankAccountId],
        );
    }
}
