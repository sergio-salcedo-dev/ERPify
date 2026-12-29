<?php

declare(strict_types=1);

namespace Erpify\Organization\Membership\Application;

use Erpify\Organization\Membership\Domain\MembershipStanding;
use Erpify\Organization\Membership\Domain\Repository\MembershipRepository;
use Erpify\Shared\Uuid\Domain\InvalidUuidException;
use Erpify\Shared\Uuid\Domain\Uuid;

/**
 * Published read use case for what a person is in the organizations they belong to, as committed now. The person is
 * one the caller has proven; an organization it asks about is one it already holds a row of (a session, the membership
 * found at sign-in), never a value a client sent.
 */
final readonly class FindMembershipStanding
{
    public function __construct(private MembershipRepository $memberships)
    {
    }

    /**
     * @throws InvalidUuidException when an id is not a well-formed UUID
     *
     * @return MembershipStanding|null `null` when the person is not a member of that organization
     */
    public function in(string $organizationId, string $userId): ?MembershipStanding
    {
        Uuid::ensure($organizationId);

        return $this->allOf($userId)[\strtolower($organizationId)] ?? null;
    }

    /**
     * @throws InvalidUuidException when the id is not a well-formed UUID
     *
     * @return array<string, MembershipStanding> keyed by the organization's id in lower case
     */
    public function allOf(string $userId): array
    {
        Uuid::ensure($userId);

        return $this->memberships->standingsOf($userId);
    }
}
