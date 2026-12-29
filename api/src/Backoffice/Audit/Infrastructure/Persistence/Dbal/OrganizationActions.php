<?php

declare(strict_types=1);

namespace Erpify\Backoffice\Audit\Infrastructure\Persistence\Dbal;

use Doctrine\DBAL\Connection;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * Reads the actions from the trail itself, name by name along an index.
 *
 * It exists because a pattern cannot be answered by an index here. `LIKE` is not leakproof, so PostgreSQL evaluates it
 * only on rows the row-level security policy has already admitted, and a trigram index over `action` is never used: a
 * fragment that matches nothing reads the organization's whole trail. The actions are a short vocabulary the code
 * declares, though, and each step below is one descent of the index on `(organization_id, action, …)`. Over 1.35
 * million rows that is a few milliseconds against two thirds of a second, and the rows are then read by equality.
 *
 * The caller reads the names before it asks for the rows, rather than embedding this query in that one: the planner
 * cannot estimate a list it has not seen, and walks the whole trail for the empty one.
 */
#[AsAlias(AuditActions::class)]
final readonly class OrganizationActions implements AuditActions
{
    public function __construct(private Connection $connection)
    {
    }

    #[Override]
    public function containing(string $organizationId, string $text): array
    {
        /** @var list<string> */
        return $this->connection->fetchFirstColumn(
            <<<'SQL'
                WITH RECURSIVE known(action) AS (
                    (
                        SELECT lowest.action FROM audit_log lowest
                        WHERE lowest.organization_id = CAST(:organization_id AS UUID)
                        ORDER BY lowest.action LIMIT 1
                    )
                    UNION ALL
                    SELECT (
                        SELECT following.action FROM audit_log following
                        WHERE following.organization_id = CAST(:organization_id AS UUID)
                          AND following.action > known.action
                        ORDER BY following.action LIMIT 1
                    )
                    FROM known WHERE known.action IS NOT NULL
                )
                SELECT action FROM known WHERE LOWER(action) LIKE LOWER(:pattern) ORDER BY action
                SQL,
            [
                'organization_id' => $organizationId,
                'pattern' => '%' . $this->escapeLikeWildcards($text) . '%',
            ],
        );
    }

    private function escapeLikeWildcards(string $value): string
    {
        // Backslash first: it is Postgres' default LIKE escape, so a literal one must not turn the
        // following %/_ escape into plain text.
        return \str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $value);
    }
}
