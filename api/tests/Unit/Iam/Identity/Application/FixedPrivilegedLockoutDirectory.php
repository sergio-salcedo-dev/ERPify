<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Application;

use Erpify\Iam\Identity\Domain\Repository\PrivilegedLockoutDirectory;
use Override;

/**
 * Answers the candidates a test staged and filters nothing, so the aggregate's own predicate is the only thing between
 * a seeded identity and an alert.
 *
 * @internal
 */
final readonly class FixedPrivilegedLockoutDirectory implements PrivilegedLockoutDirectory
{
    /**
     * @param list<string> $candidates
     */
    public function __construct(private array $candidates)
    {
    }

    #[Override]
    public function owedAlerts(): array
    {
        return $this->candidates;
    }
}
