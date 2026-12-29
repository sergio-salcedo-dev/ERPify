<?php

declare(strict_types=1);

namespace Erpify\Backoffice\Audit\Infrastructure\Persistence\Dbal;

use Override;

/**
 * Asks once and gives the same answer from then on. It is for a walk over one snapshot, whose answer cannot change, and
 * lives as long as that walk: in a service it would go on answering for the trail as it once was.
 */
final class RememberedAuditActions implements AuditActions
{
    /** @var array<string, array<string, list<string>>> by organization and text */
    private array $found = [];

    public function __construct(private readonly AuditActions $actions)
    {
    }

    #[Override]
    public function containing(string $organizationId, string $text): array
    {
        return $this->found[$organizationId][$text] ??= $this->actions->containing($organizationId, $text);
    }
}
