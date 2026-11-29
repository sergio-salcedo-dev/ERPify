<?php

declare(strict_types=1);

namespace Erpify\Backoffice\BankAccount\Application\Command;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * The body of a move: the bank account the evidence is moved to.
 */
final readonly class MoveBankAccountEvidenceCommand
{
    public function __construct(
        #[Assert\NotBlank(message: 'The bankAccountId field is required.')]
        #[Assert\Uuid(message: 'The bankAccountId must be a valid UUID.')]
        public string $bankAccountId = '',
    ) {
    }
}
