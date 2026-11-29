<?php

declare(strict_types=1);

namespace Erpify\Backoffice\BankAccount\Domain\Exception;

use Erpify\Shared\ErrorContract\Domain\Exception\DomainException;
use Erpify\Shared\ErrorContract\Domain\Exception\NotFound;

/**
 * The account holds no evidence link with this id. A link of another account answers the same, so the route tells
 * nothing about which account holds it.
 */
final class BankAccountEvidenceNotFound extends DomainException implements NotFound
{
    public static function withId(string $linkId): self
    {
        return new self(
            type: 'bank-account-evidence-not-found',
            title: 'The bank account holds no evidence with that id.',
            context: ['evidenceId' => $linkId],
        );
    }
}
