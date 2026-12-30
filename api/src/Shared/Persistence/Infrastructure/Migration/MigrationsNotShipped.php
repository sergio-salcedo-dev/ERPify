<?php

declare(strict_types=1);

namespace Erpify\Shared\Persistence\Infrastructure\Migration;

use RuntimeException;

/**
 * The directory of the migrations is missing, empty or closed to this process, so no database can be compared with it.
 */
final class MigrationsNotShipped extends RuntimeException
{
    public function __construct()
    {
        parent::__construct(
            'This image does not hold its migrations, so nobody can say which of them the database lacks.',
        );
    }
}
