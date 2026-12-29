<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Domain\Entity;

use DateInterval;
use DateTimeImmutable;
use Erpify\Iam\Identity\Domain\Entity\User;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\UserMother;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Whether the owner of a locked identity is still owed a notice, and what stamping one does to the aggregate.
 *
 * A concern of its own rather than more cases in {@see UserLockoutTest}: that file drives the lock itself —
 * the counter, the expiry, the event — while this one drives the policy layered over it, which is the only
 * home of the rule the scheduled sweep consults and restates nowhere.
 *
 * @internal
 */
#[CoversClass(User::class)]
final class UserLockoutNoticeTest extends TestCase
{
    private const string NOW = '2026-07-11T12:00:00+00:00';

    /**
     * The suppression window, driven at the aggregate because that is where the rule lives — the sweep's SQL
     * expresses candidacy and never restates any of this. Three transitions rather than a send/do-not-send
     * boolean: a predicate that only ever answered "not yet notified" would satisfy both ends and prove no
     * window exists at all.
     */
    #[Test]
    public function theNoticeWindowIsFalsifiableAtBothOfItsEdges(): void
    {
        $now = new DateTimeImmutable(self::NOW);
        $staleFrom = $now->sub(new DateInterval('P1D'));

        $neverNotified = $this->lockedAt($now);
        $this->assertSame(1, $neverNotified->lockoutOwedToOwner($staleFrom));

        $insideTheWindow = $this->lockedAt($now);
        $insideTheWindow->markLockoutNotified(1, $now->sub(new DateInterval('PT23H59M')));
        $this->lockAgain($insideTheWindow, $now);
        $this->assertNull($insideTheWindow->lockoutOwedToOwner($staleFrom));

        $justPastTheWindow = $this->lockedAt($now);
        $justPastTheWindow->markLockoutNotified(1, $staleFrom->sub(new DateInterval('PT1S')));
        $this->lockAgain($justPastTheWindow, $now);
        $this->assertSame(2, $justPastTheWindow->lockoutOwedToOwner($staleFrom));
    }

    /**
     * A stamp exactly on the cutoff still suppresses: the comparison is strictly-older-than, so the boundary
     * belongs to the window it closes and one notice can never be answered by two.
     */
    #[Test]
    public function aStampExactlyOnTheCutoffStillSuppresses(): void
    {
        $now = new DateTimeImmutable(self::NOW);
        $staleFrom = $now->sub(new DateInterval('P1D'));

        $user = $this->lockedAt($now);
        $user->markLockoutNotified(1, $staleFrom);
        $this->lockAgain($user, $now);

        $this->assertNull($user->lockoutOwedToOwner($staleFrom));
    }

    /**
     * What is owed is the lockout and not the lock: it lasts fifteen minutes, and a sign-in, an unlock or a password
     * reset may lift it sooner, so a notice that needed it in force would be lost with it.
     */
    #[Test]
    public function aLockThatLapsedOrWasLiftedUntoldIsStillOwedOnce(): void
    {
        $now = new DateTimeImmutable(self::NOW);
        $later = $now->add(new DateInterval('P3D'));
        $staleFrom = $later->sub(new DateInterval('P1D'));

        $lifted = $this->lockedAt($now);
        $lifted->clearLockout();
        $this->assertSame(1, $lifted->lockoutOwedToOwner($staleFrom));

        $lapsed = $this->lockedAt($now);
        $lapsed->recordFailedAttempt($later);
        $this->assertNull($lapsed->lockedUntil(), 'the attempt after the lapse drops the expiry');
        $this->assertSame(1, $lapsed->lockoutOwedToOwner($staleFrom));

        $lapsed->markLockoutNotified(1, $later);
        $this->assertNull($lapsed->lockoutOwedToOwner($later->add(new DateInterval('P2D'))), 'one lockout, one notice');
    }

    /** One tripped while the notice of another was in flight was not told by it. */
    #[Test]
    public function aNoticeDischargesOnlyTheLockoutItReported(): void
    {
        $now = new DateTimeImmutable(self::NOW);
        $user = $this->lockedAt($now);
        $this->lockAgain($user, $now);

        $user->markLockoutNotified(1, $now);

        $this->assertSame(2, $user->lockoutOwedToOwner($now->add(new DateInterval('PT1S'))));
    }

    #[Test]
    public function aRetiredIdentityIsOwedNoNotice(): void
    {
        $now = new DateTimeImmutable(self::NOW);
        $user = $this->lockedAt($now);

        $user->deactivate();

        $this->assertNull($user->lockoutOwedToOwner($now->sub(new DateInterval('P1D'))));
    }

    /**
     * `updatedAt` is the keyset sort key of the user register, so an unattended mailer touching it would
     * reorder the administrator list under an open cursor. Its two sibling lockout mutators spare it too.
     */
    #[Test]
    public function stampingTheNoticeLeavesTheKeysetSortKeyAlone(): void
    {
        $now = new DateTimeImmutable(self::NOW);
        $user = $this->lockedAt($now);
        $user->pullDomainEvents();

        $before = $user->getUpdatedAt();

        $user->markLockoutNotified(1, $now);

        $this->assertSame($before, $user->getUpdatedAt());
        $this->assertSame([], $user->pullDomainEvents(), 'The lock is the fact worth replaying, not the mail.');
    }

    private function lockedAt(DateTimeImmutable $now): User
    {
        $user = UserMother::create();
        $this->lockAgain($user, $now);

        return $user;
    }

    private function lockAgain(User $user, DateTimeImmutable $at): void
    {
        $user->clearLockout();

        for ($attempt = 0; $attempt < User::MAX_FAILED_ATTEMPTS; ++$attempt) {
            $user->recordFailedAttempt($at);
        }
    }
}
