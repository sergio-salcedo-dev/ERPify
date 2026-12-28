<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Backoffice\Bank\Application;

use Erpify\Backoffice\Bank\Application\BankFinder;
use Erpify\Backoffice\Bank\Domain\Repository\BankRepository;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;

/** The finder over a repository, acting for the organization the fixtures seed. */
final class BankFinderMother
{
    public static function over(BankRepository $repository): BankFinder
    {
        return new BankFinder($repository, new FixedTenantContext());
    }
}
