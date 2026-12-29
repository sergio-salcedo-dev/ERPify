<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Domain;

use DateInterval;
use DateTimeImmutable;

/**
 * How long a security notice that reached nobody waits before it is tried again: five minutes, doubled for each further
 * failure, up to six hours. A dead mail server or mailbox costs one attempt per wait instead of one per tick, and no
 * number of failures ever drops the notice.
 */
final class NoticeRetryDelay
{
    private const int FIRST_SECONDS = 300;

    private const int LONGEST_SECONDS = 21_600;

    /** Doublings past this one cannot raise the delay above {@see LONGEST_SECONDS}, nor overflow it. */
    private const int MAX_DOUBLINGS = 16;

    /** When to try again after the `$failures`-th failure, at `$now`. */
    public static function after(int $failures, DateTimeImmutable $now): DateTimeImmutable
    {
        $doublings = \min($failures - 1, self::MAX_DOUBLINGS);
        $seconds = \min(self::FIRST_SECONDS << $doublings, self::LONGEST_SECONDS);

        return $now->add(new DateInterval('PT' . $seconds . 'S'));
    }
}
