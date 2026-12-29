<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Organization\Membership\Application;

use Erpify\Organization\Membership\Application\HeldMembership;
use Erpify\Organization\Membership\Application\PersonMemberships;
use Override;

/**
 * Whoever is asked for holds these, the oldest first.
 *
 * @internal
 */
final readonly class HeldMemberships implements PersonMemberships
{
    /** @var list<HeldMembership> */
    private array $held;

    public function __construct(HeldMembership ...$held)
    {
        $this->held = \array_values($held);
    }

    /**
     * @return list<HeldMembership>
     */
    #[Override]
    public function of(string $userId): array
    {
        return $this->held;
    }
}
