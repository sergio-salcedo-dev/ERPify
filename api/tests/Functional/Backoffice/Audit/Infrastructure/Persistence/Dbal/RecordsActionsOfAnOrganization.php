<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Backoffice\Audit\Infrastructure\Persistence\Dbal;

use Doctrine\DBAL\Connection;

/** Puts an action in the trail of an organization, as the application acting for it. */
trait RecordsActionsOfAnOrganization
{
    private function record(Connection $connection, string $action, string $organizationId): void
    {
        $connection->executeStatement(
            'INSERT INTO audit_log (id, level, action, actor_type, correlation_id, metadata, occurred_on, '
            . 'organization_id) '
            . "VALUES (gen_random_uuid(), 'activity', ?, 'anonymous', gen_random_uuid(), '{}', now(), ?)",
            [$action, $organizationId],
        );
    }
}
