<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Http;

use DateTimeInterface;
use Erpify\Iam\Identity\Application\Resource\UserDetailResource;
use Erpify\Iam\Identity\Application\Resource\UserListResource;
use Erpify\Iam\Identity\Domain\Enum\SecondFactorState;
use Erpify\Iam\Identity\Domain\Projection\UserRow;
use Erpify\Iam\Identity\Domain\Repository\TotpFactorRepository;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Search\Domain\Page;

/**
 * Maps what an organization's register says of a person ({@see UserRow}) to the resource each view serializes: the
 * single place that knows each wire shape. `status` resolves to its `->value` and timestamps to ATOM strings. The
 * account's own aggregate never reaches it, so the credential never leaves the domain.
 *
 * The detail view also states whether the identity holds an enabled second factor and whether it is locked, read from
 * the factor's own table in one unlocked statement: a display hint for the reset action, true only of the instant it
 * was read, and the reset decides on the locked row.
 */
final readonly class UserResourceMapper
{
    public function __construct(private TotpFactorRepository $factors)
    {
    }

    public function toListResource(UserRow $row): UserListResource
    {
        return new UserListResource(
            $row->id,
            $row->email,
            $row->status->value,
            $this->roles($row),
            $row->createdAt->format(DateTimeInterface::ATOM),
            $row->updatedAt->format(DateTimeInterface::ATOM),
            $row->hasAvatar,
        );
    }

    /**
     * @param Page<UserRow> $page
     *
     * @return Page<UserListResource>
     */
    public function toListPage(Page $page): Page
    {
        return new Page(
            \array_map($this->toListResource(...), $page->items),
            $page->hasNext,
            $page->hasPrev,
            $page->count,
            $page->nextCursor,
            $page->prevCursor,
        );
    }

    public function toDetailResource(UserRow $row): UserDetailResource
    {
        $secondFactor = $this->factors->stateOf($row->id);

        return new UserDetailResource(
            $row->id,
            $row->email,
            $row->status->value,
            $this->roles($row),
            $row->createdAt->format(DateTimeInterface::ATOM),
            $row->updatedAt->format(DateTimeInterface::ATOM),
            $row->hasAvatar,
            SecondFactorState::NotEnabled !== $secondFactor,
            SecondFactorState::Locked === $secondFactor,
        );
    }

    /**
     * Without the stored values that are no role: they grant nothing, so a register that showed them would say that
     * somebody may do what they may not.
     *
     * @return list<string>
     */
    private function roles(UserRow $row): array
    {
        return \array_values(\array_filter(
            $row->roles,
            static fn (string $role): bool => Role::tryFrom($role) instanceof Role,
        ));
    }
}
