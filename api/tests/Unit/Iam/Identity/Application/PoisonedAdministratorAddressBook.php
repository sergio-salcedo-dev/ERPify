<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Application;

use Erpify\Iam\Identity\Domain\MailRecipient;
use Erpify\Iam\Identity\Domain\Repository\AdministratorAddressBook;
use Override;
use RuntimeException;

/**
 * An {@see AdministratorAddressBook} that fails for one identity and answers for every other, so a sweep test can put
 * a row that throws in front of one that does not.
 *
 * @internal
 */
final readonly class PoisonedAdministratorAddressBook implements AdministratorAddressBook
{
    /**
     * @param list<MailRecipient> $administrators who every other identity's alert goes to
     */
    public function __construct(
        private string $poisonedId,
        private string $failure,
        private array $administrators,
    ) {
    }

    #[Override]
    public function activeAdministratorsOtherThan(string $userId): array
    {
        if ($this->poisonedId === $userId) {
            throw new RuntimeException($this->failure);
        }

        return $this->administrators;
    }
}
