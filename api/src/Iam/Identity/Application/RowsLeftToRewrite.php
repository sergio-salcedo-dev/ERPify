<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

use RuntimeException;

/**
 * A re-sweep of somebody who still has an account found rows that name them before holding the person, so what it did
 * is undone and it starts again holding them. It never leaves {@see ResweepErasedSubjects}.
 *
 * @internal
 */
final class RowsLeftToRewrite extends RuntimeException
{
}
