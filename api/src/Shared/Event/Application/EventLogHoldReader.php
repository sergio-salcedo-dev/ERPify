<?php

declare(strict_types=1);

namespace Erpify\Shared\Event\Application;

interface EventLogHoldReader
{
    /**
     * The oldest of the transactions open now that appended to the log.
     */
    public function oldest(): ?EventLogHold;
}
