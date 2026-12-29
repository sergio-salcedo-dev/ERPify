<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Domain\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Erpify\Iam\Identity\Domain\NoticeRetryDelay;

/**
 * How the mail to one owner is going, on the row that owes it: since when it has failed, how often, and when it is
 * tried again ({@see NoticeRetryDelay}). All of it is zero or `null` while nothing has failed, and again once the mail
 * leaves.
 */
#[ORM\Embeddable]
final class NoticeRetry
{
    #[ORM\Column(name: 'attempts', type: Types::INTEGER, options: ['default' => 0])]
    private int $attempts = 0;

    #[ORM\Column(name: 'failing_since', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeImmutable $failingSince = null;

    #[ORM\Column(name: 'next_attempt_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeImmutable $nextAttemptAt = null;

    /**
     * When an operator was last told that it keeps failing, or `null` if never. Written and read across every source at
     * once by {@see \Erpify\Iam\Identity\Domain\Repository\OverdueNoticeDirectory}; here it is only cleared.
     */
    #[ORM\Column(name: 'overdue_reported_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    // @phpstan-ignore property.onlyWritten, property.unusedType (one statement reads and writes every source's)
    private ?DateTimeImmutable $overdueReportedAt = null;

    public function recordFailure(DateTimeImmutable $now): void
    {
        ++$this->attempts;
        $this->failingSince ??= $now;
        $this->nextAttemptAt = NoticeRetryDelay::after($this->attempts, $now);
    }

    public function clear(): void
    {
        $this->attempts = 0;
        $this->failingSince = null;
        $this->nextAttemptAt = null;
        $this->overdueReportedAt = null;
    }

    public function holdsAt(DateTimeImmutable $now): bool
    {
        return $this->nextAttemptAt instanceof DateTimeImmutable && $this->nextAttemptAt > $now;
    }
}
