<?php

declare(strict_types=1);

namespace Erpify\Shared\Audit\Infrastructure\Persistence;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Erpify\Shared\Audit\Application\CorrelatedErasureEntries;
use Erpify\Shared\Audit\Domain\AuditErasureEvidence;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * {@see CorrelatedErasureEntries} via plain DBAL. Both flags are raised only by an erasure pass, in the statement
 * that clears the column, and a row nobody was identified on keeps both at `false`, so the predicate matches no
 * legitimate row at any instant. It is a full scan, run once a day and on an operator's request: a partial index
 * would cost every audit write to serve a query whose expected answer is zero.
 */
#[AsAlias(CorrelatedErasureEntries::class)]
final readonly class DbalCorrelatedErasureEntries implements CorrelatedErasureEntries
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    #[Override]
    public function count(): int
    {
        $count = $this->connection->fetchOne(
            'SELECT COUNT(*) FROM audit_log WHERE correlation_id IS NOT NULL '
            . 'AND (actor_erased OR resource_erased OR action IN (:evidence))',
            ['evidence' => AuditErasureEvidence::ACTIONS],
            ['evidence' => ArrayParameterType::STRING],
        );

        return \is_numeric($count) ? (int) $count : 0;
    }
}
