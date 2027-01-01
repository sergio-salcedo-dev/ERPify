<?php

declare(strict_types=1);

namespace Erpify\Shared\Tenancy\Infrastructure\Registry;

use RuntimeException;

/**
 * A tenancy registry that is not there, is not whole or says something outside its grammar, so nobody can tell what is
 * isolated.
 */
final class UnusableTenancyRegistry extends RuntimeException
{
}
