<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

use Closure;
use Erpify\Iam\Identity\Domain\Repository\AdministratorAddressBook;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The administrators' alerts an act sends after its own commit — a disable or an administrative reset of an
 * `ADMIN`'s factor — to every other active administrator ({@see AdministratorAddressBook}, which never reads
 * `locked_until`). Each send is already best effort ({@see SendSecondStepNoticeEmailBestEffort});
 * what this adds is that reading the address book cannot fail the act either: the act has committed, so a fault here
 * must not turn its success into a 500. The fault is reported on the always-on `observability` channel, bound in
 * `services.yaml`, and never carries an address.
 */
final readonly class AlertOtherAdministratorsBestEffort
{
    public function __construct(
        private AdministratorAddressBook $administrators,
        private SendSecondStepNoticeEmailBestEffort $notices,
        private LoggerInterface $logger,
    ) {
    }

    /** The second step of `$userId`'s account locked, lifted since or not. */
    public function ofSecondStepLock(string $userId): void
    {
        $notices = $this->notices;

        $this->toEach(
            $userId,
            static fn (string $administrator): bool => $notices->sendAdministratorAlert($administrator),
        );
    }

    /** The two-step verification of `$userId`'s account was reset. */
    public function ofFactorReset(string $userId): void
    {
        $notices = $this->notices;

        $this->toEach(
            $userId,
            static fn (string $administrator): bool => $notices->sendFactorResetAdministratorAlert($administrator),
        );
    }

    /**
     * @param Closure(string): bool $send
     */
    private function toEach(string $userId, Closure $send): void
    {
        try {
            foreach ($this->administrators->activeAdministratorsOtherThan($userId) as $administrator) {
                $send($administrator);
            }
        } catch (Throwable $throwable) {
            $this->logger->warning(
                "Administrators' alert skipped after a committed act (address book unreadable).",
                ['exception' => $throwable],
            );
        }
    }
}
