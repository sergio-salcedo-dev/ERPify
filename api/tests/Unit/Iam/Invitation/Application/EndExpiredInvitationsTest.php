<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Invitation\Application;

use DateTimeImmutable;
use Erpify\Iam\Identity\Infrastructure\Messenger\Maintenance\EndExpiredInvitationsHandler;
use Erpify\Iam\Identity\Infrastructure\Messenger\Maintenance\EndExpiredInvitationsMessage;
use Erpify\Iam\Invitation\Application\EndExpiredInvitations;
use Erpify\Iam\Invitation\Domain\Repository\ExpiredInvitations;
use Erpify\Shared\Clock\Domain\SystemClock;
use Erpify\Tests\Double\Clock\FixedClock;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(EndExpiredInvitations::class)]
#[CoversClass(EndExpiredInvitationsHandler::class)]
#[CoversClass(EndExpiredInvitationsMessage::class)]
final class EndExpiredInvitationsTest extends TestCase
{
    public function testAnInvitationIsKeptThirtyDaysAfterItsLinkLapsed(): void
    {
        $now = new DateTimeImmutable('2026-07-31T10:00:00+00:00');
        SystemClock::set(FixedClock::at($now->format('c')));
        $invitations = $this->createMock(ExpiredInvitations::class);
        $invitations->expects($this->exactly(2))
            ->method('endLapsedBefore')
            ->with(new DateTimeImmutable('2026-07-01T10:00:00+00:00'))
            ->willReturn(3)
        ;
        $endExpiredInvitations = new EndExpiredInvitations($invitations, new FixedClock($now));

        $this->assertSame(3, $endExpiredInvitations->end());
        (new EndExpiredInvitationsHandler($endExpiredInvitations))(new EndExpiredInvitationsMessage());
    }
}
