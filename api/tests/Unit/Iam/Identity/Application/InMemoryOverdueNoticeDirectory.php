<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Application;

use DateTimeImmutable;
use Erpify\Iam\Identity\Domain\OverdueNotice;
use Erpify\Iam\Identity\Domain\OverdueNoticeSource;
use Erpify\Iam\Identity\Domain\Repository\OverdueNoticeDirectory;
use Override;

/**
 * {@see OverdueNoticeDirectory} in memory, which keeps what was marked as the table would.
 *
 * @internal
 */
final class InMemoryOverdueNoticeDirectory implements OverdueNoticeDirectory
{
    /** @var array<string, OverdueNotice> by id */
    private array $notices = [];

    public function owe(OverdueNoticeSource $source, string $id, string $since, int $attempts = 1): void
    {
        $this->notices[$id] = new OverdueNotice($source, $id, new DateTimeImmutable($since), $attempts, null);
    }

    #[Override]
    public function reachingNobodySince(DateTimeImmutable $instant): array
    {
        $old = \array_values(\array_filter(
            $this->notices,
            static fn (OverdueNotice $notice): bool => $notice->since <= $instant,
        ));
        \usort(
            $old,
            static fn (OverdueNotice $left, OverdueNotice $right): int => $left->since <=> $right->since,
        );

        return $old;
    }

    #[Override]
    public function markReported(array $notices, DateTimeImmutable $at): void
    {
        foreach ($notices as $notice) {
            $this->notices[$notice->id] = new OverdueNotice(
                $notice->source,
                $notice->id,
                $notice->since,
                $notice->attempts,
                $at,
            );
        }
    }
}
