<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Invitation;

use Closure;
use Erpify\Organization\Membership\Domain\Entity\Membership;
use Erpify\Organization\Membership\Domain\Repository\MembershipRepository;
use Override;

/**
 * The real {@see MembershipRepository}, with a hook right after the directed delete: the last write of a revocation's
 * unit of work, so a contender started there meets every lock the revocation takes, still uncommitted.
 *
 * @internal
 */
final readonly class ProbingMembershipRepository implements MembershipRepository
{
    /**
     * @param Closure(): void $afterTheDelete
     */
    public function __construct(
        private MembershipRepository $inner,
        private Closure $afterTheDelete,
    ) {
    }

    #[Override]
    public function save(Membership $membership): void
    {
        $this->inner->save($membership);
    }

    #[Override]
    public function remove(Membership $membership): void
    {
        $this->inner->remove($membership);
    }

    #[Override]
    public function deleteAllForUser(string $userId): int
    {
        $deleted = $this->inner->deleteAllForUser($userId);
        ($this->afterTheDelete)();

        return $deleted;
    }

    #[Override]
    public function findByUserId(string $userId): ?Membership
    {
        return $this->inner->findByUserId($userId);
    }

    #[Override]
    public function includes(string $organizationId, string $userId): bool
    {
        return $this->inner->includes($organizationId, $userId);
    }

    #[Override]
    public function findInForUpdate(string $organizationId, string $userId): ?Membership
    {
        return $this->inner->findInForUpdate($organizationId, $userId);
    }

    #[Override]
    public function standingsOf(string $userId): array
    {
        return $this->inner->standingsOf($userId);
    }

    #[Override]
    public function administratorsOf(string $organizationId): array
    {
        return $this->inner->administratorsOf($organizationId);
    }
}
