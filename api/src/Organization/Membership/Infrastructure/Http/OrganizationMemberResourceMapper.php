<?php

declare(strict_types=1);

namespace Erpify\Organization\Membership\Infrastructure\Http;

use DateTimeInterface;
use Erpify\Organization\Membership\Application\Resource\OrganizationMemberResource;
use Erpify\Organization\Membership\Application\OrganizationMember;
use Erpify\Shared\Search\Domain\Page;

/**
 * Maps the member read model to the resource DTO that is actually serialized — the single place that knows
 * the member list's wire shape.
 */
final readonly class OrganizationMemberResourceMapper
{
    public function toResource(OrganizationMember $member): OrganizationMemberResource
    {
        return new OrganizationMemberResource(
            $member->userId,
            $member->email,
            $member->status,
            $member->roles,
            $member->joinedAt->format(DateTimeInterface::ATOM),
        );
    }

    /**
     * @param Page<OrganizationMember> $page
     *
     * @return Page<OrganizationMemberResource>
     */
    public function toPage(Page $page): Page
    {
        return new Page(
            \array_map($this->toResource(...), $page->items),
            $page->hasNext,
            $page->hasPrev,
            $page->count,
            $page->nextCursor,
            $page->prevCursor,
        );
    }
}
