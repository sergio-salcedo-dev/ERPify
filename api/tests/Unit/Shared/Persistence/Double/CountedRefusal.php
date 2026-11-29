<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Shared\Persistence\Double;

use Erpify\Shared\Persistence\Domain\CommittedRefusal;
use RuntimeException;

/**
 * A refusal whose writes must stand, for the transaction seam's tests.
 *
 * @internal
 */
final class CountedRefusal extends RuntimeException implements CommittedRefusal
{
}
