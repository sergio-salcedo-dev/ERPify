<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Security;

use Doctrine\DBAL\Exception as DbalException;
use Erpify\Iam\Identity\Application\PreIdentityTimingFloor;
use Erpify\Iam\Session\Domain\Exception\SessionStoreUnavailable;
use Erpify\Organization\Membership\Application\FindMembershipStanding;
use Erpify\Organization\Membership\Domain\MembershipStanding;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Security\Http\Event\CheckPassportEvent;

/**
 * Refuses a password login for somebody no organization lets work BEFORE the password is verified, paying the timing
 * floor, so the refusal is the uniform pre-identity 401: every one of theirs suspended them, or they are a member of
 * none.
 *
 * Their account is in service, so {@see UserChecker} admits it and the mint would refuse them only after the password:
 * the right one would then be the answer that differs, in its body or in the cookie a started session leaves behind.
 *
 * A member of none is a gap in the data that whoever tries can do nothing about, so it is reported here, where the
 * answer must not: without an address or an id, because `identity:membership:missing` names them to the operator.
 * It runs where {@see LockedIdentityLoginRefusalListener} does and, like it, only on a password still to be
 * checked, so whoever proved the account otherwise is told the reason by the mint.
 */
#[AsEventListener(event: CheckPassportEvent::class, priority: LockedIdentityLoginRefusalListener::PRIORITY)]
final readonly class SuspendedMemberLoginRefusalListener
{
    public function __construct(
        private FindMembershipStanding $memberships,
        private PreIdentityTimingFloor $timingFloor,
        #[Autowire(service: 'monolog.logger.observability')]
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @throws SuspendedAccountException when no organization of theirs lets them work (the uniform 401)
     * @throws SessionStoreUnavailable   when the memberships cannot be read (503)
     */
    public function __invoke(CheckPassportEvent $event): void
    {
        $user = UnverifiedPasswordLogin::user($event);

        if (!$user instanceof SecurityUser) {
            return;
        }

        try {
            $standings = $this->memberships->allOf($user->id() ?? '');
        } catch (DbalException $exception) {
            throw SessionStoreUnavailable::storeUnreachable($exception);
        }

        $mayWorkSomewhere = \array_any(
            $standings,
            static fn (MembershipStanding $standing): bool => $standing->isActive(),
        );

        if ($mayWorkSomewhere) {
            return;
        }

        if ([] === $standings) {
            $this->logger->warning(
                'A password login was refused: no organization has the account. identity:membership:missing lists them.',
            );
        }

        $this->timingFloor->equalise();

        throw new SuspendedAccountException();
    }
}
