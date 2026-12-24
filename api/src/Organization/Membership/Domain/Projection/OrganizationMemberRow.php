<?php

declare(strict_types=1);

namespace Erpify\Organization\Membership\Domain\Projection;

use BackedEnum;
use DateTimeImmutable;
use SensitiveParameter;

/**
 * One member of an organization — a read-only projection built by a DQL `SELECT NEW` over the membership
 * JOINed to-one to the identity it binds. It is a query result, never a persisted aggregate; it lives in
 * `Domain/` because the read port
 * {@see \Erpify\Organization\Membership\Domain\Repository\OrganizationMemberSearchRepository} returns it.
 *
 * The identity's columns belong to another context, and this row names none of its types. The lifecycle
 * state arrives as whichever backed enum the owning context maps its column to; only its value is kept,
 * because this context displays the state and never reasons about it. The roles arrive as the JSON list the
 * column already holds.
 *
 * `id` and `createdAt` are the MEMBERSHIP's own — its identifier and the instant the link was granted. They
 * are named after the columns rather than after what they mean on the wire because the keyset cursor reads
 * each sort value off the row by the column's bare property name.
 */
final readonly class OrganizationMemberRow
{
    public string $status;

    /**
     * @param list<string> $roles
     */
    public function __construct(
        public string $id,
        public string $userId,
        #[SensitiveParameter]
        public string $email,
        public array $roles,
        BackedEnum $status,
        public DateTimeImmutable $createdAt,
    ) {
        $this->status = (string) $status->value;
    }
}
