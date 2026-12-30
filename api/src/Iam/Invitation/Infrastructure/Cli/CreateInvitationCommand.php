<?php

declare(strict_types=1);

namespace Erpify\Iam\Invitation\Infrastructure\Cli;

use Erpify\Iam\Invitation\Application\IssuedInvitation;
use Erpify\Iam\Invitation\Application\SendInvitation;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Console\Infrastructure\FailureReport;
use Erpify\Shared\Console\Infrastructure\LostConnection;
use Erpify\Shared\Console\Infrastructure\OperatorAddress;
use Erpify\Shared\Console\Infrastructure\ThrowableSummary;
use Erpify\Shared\Tenancy\Infrastructure\Console\OrganizationOption;
use Override;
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
 * Invites somebody to an organization: writes the `SENT` invitation and sends the email. A thin adapter over
 * {@see SendInvitation}, as the management HTTP surface is.
 *
 * **The raw accept token is printed only when it is needed or asked for**, because stdout is not a private
 * channel: it survives in scrollback, in shell history and in the logs of whatever ran the command, and the
 * value is the whole credential. Printing it unconditionally on success made every invitation pay that cost
 * for the benefit of the rare one whose email never got out. `--show-token` buys the operator that copy
 * deliberately; a failed send prints it regardless, because then out-of-band hand-over is the only way the
 * invitee ever receives the link. Under `--quiet` it is not printed even then: what a script says on its error output
 * is kept by whatever runs it.
 *
 * The coupling is the console's own classes beside the one use case.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
#[AsCommand(
    name: 'iam:invitation:create',
    description: 'Invite somebody to join an organization, by email',
)]
final class CreateInvitationCommand extends Command
{
    /** The invitation is live and nobody has been told of it. */
    public const int MAIL_NOT_SENT = 3;

    private const string FROM_STDIN = 'email-from-stdin';

    private const string ROLE = 'role';

    public function __construct(private readonly SendInvitation $sendInvitation)
    {
        parent::__construct();
    }

    #[Override]
    protected function configure(): void
    {
        $this->getDefinition()->addOption(OrganizationOption::definition());
        $this
            ->addArgument(
                'email',
                InputArgument::OPTIONAL,
                'The invitee email; prefer omitting it (it is asked for) — an argument is visible in the process list',
            )
            ->addArgument(
                'roles',
                InputArgument::IS_ARRAY | InputArgument::OPTIONAL,
                'Org-scoped roles (default: VIEWER)',
            )
            ->addOption(
                self::ROLE,
                null,
                InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
                'A role, where the email is no argument; repeat for several',
            )
            ->addOption(self::FROM_STDIN, null, InputOption::VALUE_NONE, 'Read the email from standard input')
            ->addOption(
                'show-token',
                null,
                InputOption::VALUE_NONE,
                'Print the raw accept token even when the invitation email got out',
            )
        ;
    }

    #[Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $email = $this->address($input, $io);
            $issued = $this->sendInvitation->invite($email, ...$this->resolveRoles($input));
        } catch (InvalidArgumentException $misuse) {
            FailureReport::say($io, ThrowableSummary::of($misuse));

            return Command::INVALID;
        } catch (Throwable $throwable) {
            FailureReport::say($io, LostConnection::leftTheOutcomeUnknown($throwable)
                ? 'The connection to the database was lost and the invitation may exist; no email was sent. Run it '
                . 'again: if it is refused because the address has one pending, send that one with '
                . 'iam:invitation:resend.'
                : \sprintf('Could not create the invitation: %s', ThrowableSummary::of($throwable)));

            return Command::FAILURE;
        }

        return $this->report($input, $io, $issued, $email);
    }

    private function report(InputInterface $input, SymfonyStyle $io, IssuedInvitation $issued, string $email): int
    {
        if ($issued->mailerAccepted) {
            $io->success(\sprintf('Invitation created for %s.', $email));

            if (true === $input->getOption('show-token')) {
                $io->writeln($issued->acceptToken);
            }

            return Command::SUCCESS;
        }

        FailureReport::say(
            $io,
            'The invitation is live and its email could not be sent. Send it again once mail works; until then the '
            . "same command, without --quiet, prints the link's token to hand over.",
            $this->resendOf($issued, $input),
        );
        $io->writeln($issued->acceptToken);

        return self::MAIL_NOT_SENT;
    }

    private function address(InputInterface $input, SymfonyStyle $io): string
    {
        $given = $input->getArgument('email');
        $given = \is_string($given) ? $given : null;

        if (true === $input->getOption(self::FROM_STDIN)) {
            return null === $given
                ? OperatorAddress::piped($input)
                : throw new InvalidArgumentException('Give the email as an argument or on standard input, not both.');
        }

        return $given
            ?? OperatorAddress::typed(
                $input,
                $io,
                'The email to invite',
                'joins the organization with the roles you gave.',
                \sprintf('Pipe it in with --%s.', self::FROM_STDIN),
            )
            ?? throw new InvalidArgumentException('No email was given.');
    }

    private function resendOf(IssuedInvitation $issued, InputInterface $input): string
    {
        $organizationId = $input->hasOption(OrganizationOption::NAME)
            ? $input->getOption(OrganizationOption::NAME)
            : null;

        return \sprintf(
            'iam:invitation:resend %s%s',
            \strstr($issued->acceptToken, '.', true),
            \is_string($organizationId) ? \sprintf(' --%s=%s', OrganizationOption::NAME, $organizationId) : '',
        );
    }

    /**
     * @return list<Role>
     */
    private function resolveRoles(InputInterface $input): array
    {
        $roles = [...(array) $input->getArgument('roles'), ...(array) $input->getOption(self::ROLE)];

        if ([] === $roles) {
            return [Role::VIEWER];
        }

        return \array_values(\array_map(
            Role::from(...),
            \array_filter($roles, \is_string(...)),
        ));
    }
}
