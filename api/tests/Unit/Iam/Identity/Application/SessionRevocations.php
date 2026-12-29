<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Application;

use Erpify\Iam\Identity\Application\RevokeSessionsBestEffort;
use Erpify\Iam\Session\Application\RevokeAllSessions;
use Erpify\Iam\Session\Application\RevokeOrganizationSessions;
use Erpify\Iam\Session\Domain\Repository\OrganizationSessions;
use Erpify\Iam\Session\Domain\Repository\SessionRepository;
use Erpify\Shared\Clock\Domain\SystemClock;
use Erpify\Tests\Double\Clock\FixedClock;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Unit\Iam\Session\Application\InlineTransactionManager;
use Erpify\Tests\Unit\Iam\Session\Application\InMemorySessionRepository;
use Erpify\Tests\Unit\Iam\Session\Application\RecordingEventBus;
use Erpify\Tests\Unit\Iam\Session\Application\RecordingSessionSubjectLock;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * The real teardown of the sessions of a person, everywhere or in one organization, over the store a test reads.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") it builds the real collaborators
 */
final readonly class SessionRevocations
{
    public static function bestEffort(
        InMemorySessionRepository $sessions,
        ?LoggerInterface $logger = null,
    ): RevokeSessionsBestEffort {
        return self::over($sessions, $sessions, $logger);
    }

    public static function over(
        SessionRepository $sessions,
        OrganizationSessions $ofAnOrganization,
        ?LoggerInterface $logger = null,
    ): RevokeSessionsBestEffort {
        $clock = new FixedClock(SystemClock::now());

        return new RevokeSessionsBestEffort(
            new RevokeAllSessions(
                $sessions,
                new RecordingEventBus(),
                new InlineTransactionManager(),
                $clock,
                new RecordingSessionSubjectLock(),
            ),
            new RevokeOrganizationSessions(
                $ofAnOrganization,
                new RecordingEventBus(),
                new InlineTransactionManager(),
                $clock,
                new RecordingSessionSubjectLock(),
                new FixedTenantContext(),
            ),
            $logger ?? new NullLogger(),
        );
    }
}
