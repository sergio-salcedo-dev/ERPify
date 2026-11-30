<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Domain\Repository;

/**
 * The identities whose second factor owes its owner a notice: a lock not yet told, an accepted code that cleared
 * enough consecutive refusals to be worth telling, or a recovery code used. A read model for the maintenance tick
 * that sends them; it decides nothing, because each candidate is re-read under its rows' locks before a notice is
 * sent or stamped.
 */
interface SecondStepNoticeDirectory
{
    /**
     * @return list<string> the ids of the identities owed a notice, in id order
     */
    public function owedNotices(): array;
}
