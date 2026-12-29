<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Organization\Membership\Application;

use Erpify\Organization\Membership\Domain\Entity\Membership;
use Erpify\Organization\Membership\Domain\Exception\MembershipCardinalityViolated;
use Erpify\Organization\Membership\Domain\Repository\MembershipRepository;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Unit\Shared\Persistence\Double\LockOrderJournal;
use Override;
use Throwable;

/**
 * In-memory {@see MembershipRepository} that records saves, so a test can assert which membership a use
 * case grants and which user it belongs to.
 *
 * @internal
 */
final class InMemoryMembershipRepository implements MembershipRepository
{
    public bool $removeCalled = false;

    /**
     * userIds passed to the directed bulk delete. Recorded rather than inferred from the store, because "the
     * statement never ran" and "it ran and matched nothing" are the same empty store and a different claim.
     *
     * @var list<string>
     */
    public array $deleteAllForUserCalls = [];

    /** @var list<Membership> */
    public array $saved = [];

    public int $saves = 0;

    /** Set when a test is asserting where this table's row lock falls among other tables'. */
    public ?LockOrderJournal $lockOrderJournal = null;

    /** Raised by the read of a person's standings, as the driver raises it when the store does not answer. */
    public ?Throwable $unreadable = null;

    #[Override]
    public function save(Membership $membership): void
    {
        ++$this->saves;

        if (!\in_array($membership, $this->saved, true)) {
            $this->saved[] = $membership;
        }
    }

    /**
     * Drops the row as well as recording the call. A double that only flipped the flag would let "the
     * membership is gone" pass against a store that still holds it — the assertion and the fact would have
     * nothing to do with each other.
     */
    #[Override]
    public function remove(Membership $membership): void
    {
        $this->removeCalled = true;
        $this->saved = \array_values(
            \array_filter($this->saved, static fn (Membership $m): bool => $m !== $membership),
        );
    }

    /**
     * Every lookup below compares case-insensitively, like the columns they stand in for: `membership.user_id`
     * and `membership.organization_id` are Postgres `uuid`, so the real adapter matches one id spelled in
     * either case. A `!==` would make the double STRICTER than production — and the divergence would be
     * invisible, because no test can fail on it. Applying it to the delete alone would leave the reads free
     * to disagree with the delete about which rows exist.
     */
    #[Override]
    public function deleteAllForUser(string $userId): int
    {
        $this->deleteAllForUserCalls[] = $userId;

        $remaining = \array_values(\array_filter(
            $this->saved,
            static fn (Membership $m): bool => 0 !== \strcasecmp($m->userId(), $userId),
        ));
        $deleted = \count($this->saved) - \count($remaining);
        $this->saved = $remaining;

        return $deleted;
    }

    /**
     * Refuses a second match as the adapter does: answering with the first would let a use-case test pass over
     * an organization production never picks.
     */
    #[Override]
    public function findByUserId(string $userId): ?Membership
    {
        $matches = \array_values(\array_filter(
            $this->saved,
            static fn (Membership $m): bool => 0 === \strcasecmp($m->userId(), $userId),
        ));

        if (\count($matches) > 1) {
            throw MembershipCardinalityViolated::severalForOneUser();
        }

        return $matches[0] ?? null;
    }

    #[Override]
    public function includes(string $organizationId, string $userId): bool
    {
        return \array_any(
            $this->saved,
            static fn (Membership $m): bool => 0 === \strcasecmp($m->userId(), $userId)
                && 0 === \strcasecmp($m->organizationId(), $organizationId),
        );
    }

    #[Override]
    public function findInForUpdate(string $organizationId, string $userId): ?Membership
    {
        $this->lockOrderJournal?->locked(LockOrderJournal::MEMBERSHIP);

        return \array_find(
            $this->saved,
            static fn (Membership $m): bool => 0 === \strcasecmp($m->userId(), $userId)
                && 0 === \strcasecmp($m->organizationId(), $organizationId),
        );
    }

    #[Override]
    public function standingsOf(string $userId): array
    {
        if ($this->unreadable instanceof Throwable) {
            throw $this->unreadable;
        }

        $standings = [];

        foreach ($this->saved as $membership) {
            if (0 === \strcasecmp($membership->userId(), $userId)) {
                $standings[\strtolower($membership->organizationId())] = $membership->standing();
            }
        }

        \ksort($standings);

        return $standings;
    }

    #[Override]
    public function administratorsOf(string $organizationId): array
    {
        $userIds = [];

        foreach ($this->saved as $membership) {
            if (
                0 === \strcasecmp($membership->organizationId(), $organizationId)
                && $membership->standing()->administers()
            ) {
                $userIds[] = $membership->userId();
            }
        }

        \sort($userIds);

        return $userIds;
    }

    /**
     * Seeds a membership as if it had always been there: it counts as no save and leaves no event.
     */
    public function join(string $userId, string $organizationId, Role ...$roles): Membership
    {
        $membership = Membership::grant(Uuid::generate(), $userId, $organizationId, ...$roles);
        $membership->pullDomainEvents();
        $this->saved[] = $membership;

        return $membership;
    }
}
