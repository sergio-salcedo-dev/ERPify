<?php

declare(strict_types=1);

namespace Erpify\Tests\Support\OpenApi;

use RuntimeException;

/**
 * The generator met code it cannot state truthfully as a contract. It stops rather than emit a guess.
 *
 * @internal contract-generator support
 */
final class ContractDerivationFailed extends RuntimeException
{
}
