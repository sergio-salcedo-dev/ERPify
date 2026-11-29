<?php

declare(strict_types=1);

namespace Erpify\Shared\Persistence\Infrastructure;

use Erpify\Shared\Persistence\Domain\CommittedRefusal;

/**
 * Where {@see DoctrineTransactionManager} parks a {@see CommittedRefusal} caught inside a unit of work, so the unit
 * can return — and commit — before the refusal is rethrown outside it.
 *
 * @internal
 */
final class CommittedRefusalSlot
{
    public ?CommittedRefusal $refusal = null;
}
