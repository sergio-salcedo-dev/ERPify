<?php

declare(strict_types=1);

namespace Erpify\Tests\Support;

use Erpify\Iam\Identity\Application\SecondStep;
use Erpify\Iam\Identity\Domain\HashedPassword;
use Erpify\Iam\Identity\Domain\Repository\UserRepository;
use Erpify\Iam\Invitation\Application\AcceptanceProof;

/**
 * Accepting an invitation as the holder of the account, its password proven and no second step asked, without the
 * password: for a test whose subject is what the acceptance does and not what it asks.
 */
final class AccountProof
{
    public static function given(UserRepository $users): AcceptanceProof
    {
        return AcceptanceProof::ofAccount(static function (string $accountId) use ($users): SecondStep {
            $statement = SecondStep::notRequired($accountId);
            $password = $users->findById($accountId)?->passwordHash();

            return $password instanceof HashedPassword ? $statement->behind($password) : $statement;
        });
    }
}
