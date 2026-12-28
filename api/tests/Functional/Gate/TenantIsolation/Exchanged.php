<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Gate\TenantIsolation;

/**
 * One request, what it was answered and what it did.
 *
 * @internal
 */
final readonly class Exchanged
{
    public function __construct(public WireRequest $request, public WireAnswer $answer, public RowDifference $rows)
    {
    }
}
