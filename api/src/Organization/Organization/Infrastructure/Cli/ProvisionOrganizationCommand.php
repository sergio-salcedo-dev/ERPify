<?php

declare(strict_types=1);

namespace Erpify\Organization\Organization\Infrastructure\Cli;

use Erpify\Organization\Organization\Application\ProvisionedOrganization;
use Erpify\Organization\Organization\Application\ProvisionOrganization;
use Erpify\Organization\Organization\Domain\Exception\FirstAdministratorRequired;
use Erpify\Organization\Organization\Domain\Exception\InstallationNotIsolated;
use Erpify\Shared\Console\Infrastructure\ThrowableSummary;
use Erpify\Shared\Tenancy\Infrastructure\Console\OrganizationOption;
use Override;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Input\StreamableInputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

/**
 * Creates an organization from the host, and invites its first administrator.
 *
 * The administrator's address is asked for at the terminal, or read from standard input when the option says so. It is
 * never an argument, which the process list shows and a record of the console may keep. With neither, nothing is read:
 * a command that waited for an address nobody is there to type would hang a deployment.
 *
 * The coupling is the console's own classes beside the refusals it words.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
#[AsCommand(
    name: 'organization:provision',
    description: 'Create an organization and invite its first administrator',
)]
final class ProvisionOrganizationCommand extends Command
{
    /** The organization exists and the invitation of its administrator did not leave. */
    public const int INVITATION_NOT_SENT = 3;

    private const string FROM_STDIN = 'administrator-from-stdin';

    public function __construct(private readonly ProvisionOrganization $provisionOrganization)
    {
        parent::__construct();
    }

    #[Override]
    protected function configure(): void
    {
        $this
            ->addArgument('name', InputArgument::REQUIRED, 'The organization display name')
            ->addOption(
                self::FROM_STDIN,
                null,
                InputOption::VALUE_NONE,
                "Read the first administrator's email from the first line of standard input",
            )
        ;
    }

    #[Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $name = $input->getArgument('name');

        if (!\is_string($name) || '' === \trim($name)) {
            $io->error('The name argument is required.');

            return Command::INVALID;
        }

        $address = $this->administratorAddress($input, $io);

        if (null === $address && true === $input->getOption(self::FROM_STDIN)) {
            $io->error('Standard input held no email.');

            return Command::INVALID;
        }

        try {
            $organization = $this->provisionOrganization->provision($name, $address);
        } catch (InstallationNotIsolated $refusal) {
            $io->error('This installation cannot hold another organization yet. What it owes first:');
            $io->listing($refusal->debts);

            return Command::FAILURE;
        } catch (FirstAdministratorRequired) {
            $io->error(\sprintf(
                'Every organization after the first is created with the address of its first administrator. '
                . 'Type it at the prompt, or pipe it in with --%s.',
                self::FROM_STDIN,
            ));

            return Command::FAILURE;
        } catch (Throwable $throwable) {
            $io->error(\sprintf('Could not provision the organization: %s', ThrowableSummary::of($throwable)));

            return Command::FAILURE;
        }

        return $this->report($io, $organization);
    }

    private function administratorAddress(InputInterface $input, SymfonyStyle $io): ?string
    {
        $stream = $input instanceof StreamableInputInterface ? $input->getStream() : null;

        if (true === $input->getOption(self::FROM_STDIN)) {
            return self::written(\fgets($stream ?? STDIN));
        }

        // A stream handed to the input is one somebody has already written the answers to.
        if (!$input->isInteractive() || (null === $stream && !\stream_isatty(STDIN))) {
            return null;
        }

        return self::written($io->ask("The first administrator's email (only the first organization may have none)"));
    }

    private static function written(mixed $line): ?string
    {
        $address = \is_string($line) ? \trim($line) : '';

        return '' === $address ? null : $address;
    }

    private function report(SymfonyStyle $io, ProvisionedOrganization $organization): int
    {
        $io->success(\sprintf('Provisioned organization %s (%s).', $organization->name, $organization->id));

        if (null === $organization->invitationId) {
            $io->note('It has no administrator. Create one with organization:administrator:create.');

            return Command::SUCCESS;
        }

        if ($organization->mailerAccepted) {
            $io->writeln('The invitation of its first administrator is on its way.');

            return Command::SUCCESS;
        }

        $io->error('The invitation of its first administrator could not be sent. Send it again once mail works; until '
            . "then the same command prints the link's token to hand over:");
        $io->writeln(\sprintf(
            'iam:invitation:resend %s --%s=%s',
            $organization->invitationId,
            OrganizationOption::NAME,
            $organization->id,
        ));

        return self::INVITATION_NOT_SENT;
    }
}
