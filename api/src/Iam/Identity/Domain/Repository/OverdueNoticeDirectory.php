<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Domain\Repository;

use DateTimeImmutable;
use Erpify\Iam\Identity\Domain\OverdueNotice;

/**
 * Every security notice that keeps reaching nobody, whoever it is owed to: the administrators' alerts, and the two
 * notices mailed to the owner of an account. It says since when each has; whether that has to be reported is
 * {@see OverdueNotice::isToReportAt()}'s to decide.
 */
interface OverdueNoticeDirectory
{
    /**
     * @return list<OverdueNotice> those that have reached nobody since `$instant` or before, the oldest first
     */
    public function reachingNobodySince(DateTimeImmutable $instant): array;

    /** @param list<OverdueNotice> $notices */
    public function markReported(array $notices, DateTimeImmutable $at): void;
}
