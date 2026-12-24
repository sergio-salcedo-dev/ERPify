<?php

declare(strict_types=1);

namespace Erpify\Organization\Membership\Infrastructure\Http;

use DateTimeInterface;
use Erpify\Organization\Membership\Application\Resource\OrganizationMemberResource;
use Erpify\Organization\Membership\Domain\Projection\OrganizationMemberRow;
use Erpify\Shared\Search\Domain\Page;

/**
 * Maps the member projection to the resource DTO that is actually serialized — the single place that knows
 * the member list's wire shape. The membership's own id stays behind: it positions the keyset cursor and
 * addresses nothing a client can call.
 */
final readonly class OrganizationMemberResourceMapper
{
    public function toResource(OrganizationMemberRow $row): OrganizationMemberResource
    {
        return new OrganizationMemberResource(
            $row->userId,
            $row->email,
            $row->status,
            $row->roles,
            $row->createdAt->format(DateTimeInterface::ATOM),
        );
    }

    /**
     * @param Page<OrganizationMemberRow> $page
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
