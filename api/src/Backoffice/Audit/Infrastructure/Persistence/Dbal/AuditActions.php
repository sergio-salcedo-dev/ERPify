<?php

declare(strict_types=1);

namespace Erpify\Backoffice\Audit\Infrastructure\Persistence\Dbal;

/** The distinct actions an organization's audit trail holds, searched by a fragment of their name. */
interface AuditActions
{
    /**
     * @return list<string> the actions whose name contains the text, whatever its case
     */
    public function containing(string $organizationId, string $text): array;
}
