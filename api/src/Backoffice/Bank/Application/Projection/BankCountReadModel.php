<?php

declare(strict_types=1);

namespace Erpify\Backoffice\Bank\Application\Projection;

/**
 * Read-model port for the `bank_count` projection: one running total per organization, maintained by
 * {@see BankCountProjector} and read by the count endpoint. {@see reset()} exists for a rebuild,
 * which empties it before replaying the event store from `sequence` 0.
 */
interface BankCountReadModel
{
    public function increment(string $organizationId): void;

    public function decrement(string $organizationId): void;

    /** The organization's total, 0 for one that never had a bank. */
    public function total(string $organizationId): int;

    /** Empties the totals of every organization. */
    public function reset(): void;
}
