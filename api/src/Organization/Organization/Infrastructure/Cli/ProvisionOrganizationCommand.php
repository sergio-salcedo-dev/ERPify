<?php

declare(strict_types=1);

namespace Erpify\Organization\Organization\Infrastructure\Cli;

use Doctrine\DBAL\Exception as DbalException;
use Doctrine\DBAL\Exception\DriverException;
use Erpify\Organization\Organization\Application\ProvisionedOrganization;
use Erpify\Organization\Organization\Application\ProvisionOrganization;
use Erpify\Organization\Organization\Domain\Exception\FirstAdministratorRequired;
use Erpify\Organization\Organization\Domain\Exception\InstallationNotIsolated;
use Erpify\Shared\Console\Infrastructure\FailureReport;
use Erpify\Shared\Console\Infrastructure\OperatorAddress;
use Erpify\Shared\Console\Infrastructure\ThrowableSummary;
use Erpify\Shared\Persistence\Infrastructure\Migration\PendingMigrations;
use Erpify\Shared\Tenancy\Infrastructure\Console\OrganizationOption;
use Override;
use SensitiveParameter;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Exception\InvalidArgumentException;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

/**
 * Creates an organization from the host, and invites its first administrator.
 *
 * The administrator's address is asked for at the terminal, or read from standard input when the option says so
 * ({@see OperatorAddress}). With neither it is refused, unless the other option says that nobody is to administer it:
 * going on without one would drop the address somebody piped in and forgot to announce.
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

    private const string WITHOUT = 'without-administrator';

    /** The section of the guide for a schema no migration can move until there is an organization. */
    private const string GUIDE_SECTION = 'An upgrade refused for want of an organization';

    /** The section with what to do after each way of ending. */
    private const string PROVISIONING_SECTION = 'Provisioning another organization';

    public function __construct(
        private readonly ProvisionOrganization $provisionOrganization,
        private readonly PendingMigrations $migrations,
    ) {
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
            ->addOption(
                self::WITHOUT,
                null,
                InputOption::VALUE_NONE,
                'Create it with nobody to administer it, which only the first organization may',
            )
        ;
    }

    #[Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $name = $this->name($input);
            $this->provisionOrganization->ensureMayBeCreated($name);
            $address = $this->administratorAddress($input, $io);

            return $this->provision($io, $name, $address);
        } catch (InvalidArgumentException $misuse) {
            FailureReport::say($io, ThrowableSummary::of($misuse));

            return Command::INVALID;
        } catch (Throwable $refusal) {
            $this->explain($io, $refusal);

            return Command::FAILURE;
        }
    }

    private function provision(SymfonyStyle $io, string $name, #[SensitiveParameter] ?string $address): int
    {
        try {
            $organization = $this->provisionOrganization->provision($name, $address);
        } catch (Throwable $failure) {
            if (!self::leftTheOutcomeUnknown($failure)) {
                throw $failure;
            }

            FailureReport::say($io, \sprintf(
                'The connection to the database was lost and the organization may exist, with its invitation. Look '
                . 'before you try again: "%s" in docs/deployment-guide.md has the query.',
                self::PROVISIONING_SECTION,
            ));

            return Command::FAILURE;
        }

        return $this->report($io, $organization);
    }

    /** The server did not answer, so a commit it was sent may have been carried out. */
    private static function leftTheOutcomeUnknown(Throwable $failure): bool
    {
        if (!$failure instanceof DriverException) {
            return false;
        }

        $state = (string) $failure->getSQLState();

        return 'HY000' === $state || \str_starts_with($state, '08') || \str_starts_with($state, '57P');
    }

    private function name(InputInterface $input): string
    {
        $name = $input->getArgument('name');

        if (!\is_string($name) || '' === \trim($name)) {
            throw new InvalidArgumentException('The name argument is required.');
        }

        if (true === $input->getOption(self::FROM_STDIN) && true === $input->getOption(self::WITHOUT)) {
            throw new InvalidArgumentException(\sprintf(
                'Give --%s or --%s, not both.',
                self::FROM_STDIN,
                self::WITHOUT,
            ));
        }

        return $name;
    }

    private function explain(SymfonyStyle $io, Throwable $refusal): void
    {
        if ($refusal instanceof InstallationNotIsolated) {
            $owes = 'This installation cannot hold another organization yet. What it owes first:';
            FailureReport::say($io, $owes, ...($io->isQuiet() ? $refusal->debts : []));
            $io->listing($refusal->debts);

            return;
        }

        $behind = $refusal instanceof DbalException ? $this->pendingMigrations() : 0;

        FailureReport::say($io, match (true) {
            $refusal instanceof FirstAdministratorRequired => \sprintf(
                'Every organization after the first is created with the address of its first administrator. '
                . 'Type it at the prompt, or pipe it in with --%s.',
                self::FROM_STDIN,
            ),
            0 < $behind => \sprintf(
                'The database is behind this release: %d of its migrations have not run, and nothing was created. '
                . 'If they do not run because there is no organization, follow "%s" in docs/deployment-guide.md.',
                $behind,
                self::GUIDE_SECTION,
            ),
            default => \sprintf('Could not provision the organization: %s', ThrowableSummary::of($refusal)),
        });
    }

    /** None when the database cannot say: what failed first is then what the operator has to read. */
    private function pendingMigrations(): int
    {
        try {
            return \count($this->migrations->versions());
        } catch (Throwable) {
            return 0;
        }
    }

    /**
     * @return string|null none when whoever runs it says that nobody is to administer it
     */
    private function administratorAddress(InputInterface $input, SymfonyStyle $io): ?string
    {
        return match (true) {
            true === $input->getOption(self::FROM_STDIN) => OperatorAddress::piped($input),
            true === $input->getOption(self::WITHOUT) => null,
            default => OperatorAddress::typed(
                $input,
                $io,
                "The first administrator's email (only the first organization may have none)",
                'becomes the administrator of the organization.',
                \sprintf(
                    'Pipe it in with --%s, or say with --%s that the first organization starts with nobody.',
                    self::FROM_STDIN,
                    self::WITHOUT,
                ),
            ),
        };
    }

    private function report(SymfonyStyle $io, ProvisionedOrganization $organization): int
    {
        $io->success(\sprintf('Provisioned organization %s (%s).', $organization->name, $organization->id));

        if (null === $organization->invitationId) {
            $io->note('It has no administrator. Create one with organization:administrator:create.');

            return Command::SUCCESS;
        }

        $resend = \sprintf(
            'iam:invitation:resend %s --%s=%s',
            $organization->invitationId,
            OrganizationOption::NAME,
            $organization->id,
        );

        if (!$organization->mailerAccepted) {
            FailureReport::say(
                $io,
                'The invitation of its first administrator could not be sent. Send it again once mail works; '
                . "until then the same command prints the link's token to hand over.",
                ...($io->isQuiet() ? [$resend] : []),
            );
        }

        $io->writeln('This sends the invitation of its first administrator again:');
        $io->writeln(
            $resend,
            $organization->mailerAccepted ? OutputInterface::VERBOSITY_QUIET : OutputInterface::VERBOSITY_NORMAL,
        );

        return $organization->mailerAccepted ? Command::SUCCESS : self::INVITATION_NOT_SENT;
    }
}
