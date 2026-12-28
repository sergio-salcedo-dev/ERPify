<?php

declare(strict_types=1);

namespace Erpify\Organization\Organization\Infrastructure\Cli;

use Erpify\Organization\Organization\Domain\Entity\Organization;
use Erpify\Organization\Organization\Domain\Repository\OrganizationRepository;
use Erpify\Shared\Tenancy\Infrastructure\Console\OrganizationOption;
use Erpify\Shared\Tenancy\Infrastructure\ScopedTenantContext;
use Erpify\Shared\Uuid\Domain\Uuid;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Exception\InvalidOptionException;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * Puts the organization a console command acts for in context before the command runs, for every command that
 * declares {@see OrganizationOption} and for no other.
 *
 * Named, it must exist. Left out, it is the installation's organization while there is exactly one; from the
 * second on the command is refused rather than run against whichever row the database returned first. With
 * none provisioned there is nothing to choose, so the command runs and gives its own answer.
 *
 * A refusal never repeats the value it was given: it is an operator's input on its way to a log.
 */
final readonly class CommandTenantListener
{
    public function __construct(
        private ScopedTenantContext $tenant,
        private OrganizationRepository $organizations,
    ) {
    }

    #[AsEventListener(event: ConsoleEvents::COMMAND)]
    public function onCommand(ConsoleCommandEvent $event): void
    {
        if (true !== $event->getCommand()?->getDefinition()->hasOption(OrganizationOption::NAME)) {
            return;
        }

        $named = $event->getInput()->getOption(OrganizationOption::NAME);

        $this->tenant->enter(null === $named ? $this->theOnlyOne() : $this->existing($named));
    }

    #[AsEventListener(event: ConsoleEvents::TERMINATE)]
    public function onTerminate(): void
    {
        $this->tenant->leave();
    }

    private function theOnlyOne(): ?string
    {
        if ($this->organizations->count() > 1) {
            throw new InvalidOptionException(\sprintf(
                'This installation holds more than one organization: name the one to act for with --%s=<id>.',
                OrganizationOption::NAME,
            ));
        }

        return $this->organizations->findTheOne()?->getId();
    }

    private function existing(mixed $named): string
    {
        $organization = \is_string($named) && Uuid::isValid($named) ? $this->organizations->findById($named) : null;

        return ($organization instanceof Organization ? $organization->getId() : null)
            ?? throw new InvalidOptionException(\sprintf(
                'The --%s option does not name an organization of this installation.',
                OrganizationOption::NAME,
            ));
    }
}
