<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Application;

use Erpify\Iam\Identity\Domain\Repository\AdministratorAddressBook;
use Override;
use RuntimeException;

/**
 * An address book whose read fails, as a lost database connection would after an act has committed.
 *
 * @internal
 */
final readonly class UnreadableAdministratorAddressBook implements AdministratorAddressBook
{
    #[Override]
    public function activeAdministratorsOtherThan(string $userId): array
    {
        throw new RuntimeException('the address book is unreachable');
    }
}
