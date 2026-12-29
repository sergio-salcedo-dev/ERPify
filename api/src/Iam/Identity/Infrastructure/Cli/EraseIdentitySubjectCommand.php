<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Cli;

use Closure;
use Erpify\Iam\Identity\Application\EraseSubjectByAddress;
use Erpify\Iam\Identity\Application\FulfilIdentityErasure;
use Erpify\Iam\Identity\Application\FulfilIdentityErasureResult;
use Erpify\Iam\Identity\Domain\Email;
use Erpify\Iam\Identity\Domain\Exception\AdministratorErasureRequiresDemotion;
use Erpify\Iam\Identity\Domain\Exception\InvalidEmail;
use Erpify\Organization\Membership\Application\FindMembershipStanding;
use Erpify\Organization\Membership\Domain\MembershipStanding;
use Erpify\Shared\Console\Infrastructure\ConfirmedErasureCommand;
use Erpify\Shared\Console\Infrastructure\ThrowableSummary;
use Erpify\Shared\Privacy\Application\ErasedPersonReferences;
use Erpify\Shared\Uuid\Domain\Uuid;
use Override;
use SensitiveParameter;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Input\StreamableInputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

/**
 * GDPR "right to erasure" for an identity subject, run as one chained operation through
 * {@see FulfilIdentityErasure}: it removes or anonymises every link
 * {@see FulfilIdentityErasureResult::ERASED_CATEGORIES} names — that map is the only enumeration of what the
 * chain erases, and every enumeration of the chain's links this command prints is rendered from it — atomically,
 * leaving `GDPR_SUBJECT_ERASED` and `GDPR_ERASURE_EXECUTED` security entries as the compliance record. Because
 * it shares that use case with the identity console, the CLI also enforces the ≥1-active-administrator guard
 * (erasing the last active admin fails).
 * The `system` actor it runs as carries no id, so the self-erasure refusal never applies. The additive
 * `audit:gdpr:erase` command remains for anonymising an actor's trail without erasing the identity.
 *
 * **Exit codes are this command's contract with an unattended caller**, which reads `$?` and never the screen:
 * `SUCCESS` means the subject is erased, that the no-op the operator asked for (`--dry-run`, or a
 * confirmation answered "no") happened, or that there was nothing left to erase — a valid id naming no live
 * subject, which is where a typo'd-but-well-formed id lands; `FAILURE` means the erasure was attempted and
 * did not complete;
 * `INVALID` means no erasure was attempted and the command line is what needs repairing — a malformed id, or
 * a confirmation this run could not put. `INVALID` is therefore the one code a caller must not retry on.
 *
 * Three spellings suppress the message of a confirmation that could not be put, while still refusing:
 * `--quiet`, `--silent`, and a negative `SHELL_VERBOSITY` inherited from a parent process. An unattended run
 * that means to erase passes `--force`. What no exit code here can cover is a command line the console cannot
 * **bind** — an unknown option, a wrong arity, a mistyped name — which raises before `execute()` and exits
 * `1`, so "never retry on `INVALID`" is a floor on retries rather than a partition of them.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the console's own types and each refusal it words
 */
#[AsCommand(
    name: 'identity:gdpr:erase-subject',
    description: "Irreversibly erase an identity subject's data and audit trail (GDPR right to erasure)",
)]
final class EraseIdentitySubjectCommand extends ConfirmedErasureCommand
{
    /**
     * Two of the consent labels carry a comma, so a comma here would make the rendered list read as more
     * categories than there are. Public so the pin on the prompt can assert the labels are not merely
     * present but separable.
     */
    public const string CATEGORY_SEPARATOR = '; ';

    public function __construct(
        private readonly FulfilIdentityErasure $eraser,
        private readonly EraseSubjectByAddress $eraseByAddress,
        private readonly FindMembershipStanding $memberships,
    ) {
        parent::__construct();
    }

    #[Override]
    protected function configure(): void
    {
        $this
            ->addArgument('user-id', InputArgument::OPTIONAL, 'The user id (UUID) to erase')
            ->addOption(
                'by-address',
                null,
                InputOption::VALUE_NONE,
                'Ask for the email address instead, which is never written on the command line',
            )
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Report the target without mutating anything')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Skip the confirmation prompt')
            ->setHelp(\sprintf(
                "%s %s.\n\n%s",
                'The <info>%command.name%</info> command erases an identity subject atomically. It removes or '
                . 'anonymises',
                $this->categories(),
                <<<'HELP'
                The business-log rewrite covers <comment>event_store</comment> in the aggregate column and inside
                the stored JSON alike. The erasure self-audits as <comment>GDPR_SUBJECT_ERASED</comment> and
                <comment>GDPR_ERASURE_EXECUTED</comment> security entries, and is refused while the
                subject holds the administrator role in any organization; the refusal names which.

                Exit codes: <comment>0</comment> erased, the no-op you asked for, or nothing left to
                erase; <comment>1</comment> the erasure was attempted and failed; <comment>2</comment> nothing
                was attempted and the command line needs fixing — a malformed id, or a confirmation this run
                could not put. Do not retry on <comment>2</comment>. A run that cannot be asked
                (<comment>--no-interaction</comment>, a closed or already-exhausted stdin,
                <comment>--quiet</comment>, <comment>--silent</comment>, or a negative
                <comment>SHELL_VERBOSITY</comment>) needs <comment>--force</comment> to erase.

                With <comment>--by-address</comment> it asks for the email address without showing it, or reads one
                line from a pipe, also when the run cannot be asked. It erases the account that has it, if any, and
                every pending invitation to it in every organization. That is the way for somebody who never had an
                account, or whose account an administrator erased already. Given the id a
                register shows for a pending invitation, it ends every pending invitation to that address, and no
                account.

                  <info>php %command.full_name% <user-id> --dry-run</info>
                  <info>php %command.full_name% <user-id></info>
                  <info>php %command.full_name% <user-id> --force</info>
                  <info>php %command.full_name% --by-address</info>
                  <info>… | php %command.full_name% --by-address --force --no-interaction</info>
                HELP,
            ))
        ;
    }

    #[Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $userId = $input->getArgument('user-id');
        $byAddress = true === $input->getOption('by-address');

        if ($byAddress === (null !== $userId)) {
            $this->fail($io, 'Name the subject by its user-id or with --by-address, one of the two.');

            return Command::INVALID;
        }

        return $byAddress ? $this->eraseTheOneAsked($io, $input) : $this->eraseTheOneNamed($io, $input, $userId);
    }

    /**
     * Rendered from {@see FulfilIdentityErasureResult::ERASED_CATEGORIES} rather than written here: this
     * sentence is the whole of what the operator consents to, so it may not describe less than the chain
     * destroys, and a hand-written one did — it named eight links while the result carried nine.
     *
     * The categories are joined with a semicolon because two of the labels contain a comma of their own, so
     * a comma-joined list reads as more entries than there are; `FulfilIdentityErasureResultTest` refuses a
     * label carrying the separator, which is what keeps that true of a label added later.
     */
    #[Override]
    protected function confirmationQuestion(): string
    {
        return \sprintf(
            'Irreversibly erase this subject? This removes or anonymises %s.',
            $this->categories(),
        );
    }

    private function eraseTheOneNamed(SymfonyStyle $io, InputInterface $input, mixed $userId): int
    {
        if (!\is_string($userId) || !Uuid::isValid($userId)) {
            $this->fail($io, 'The user-id must be a valid UUID.');

            return Command::INVALID;
        }

        $io->writeln(\sprintf('Identity subject: %s', $userId));

        return $this->preflight($io, $input) ?? $this->attempt(
            $io,
            function () use ($io, $userId): void {
                $this->reportErasure($io, $userId, $this->eraser->execute($userId));
            },
        );
    }

    /**
     * The address goes nowhere but to the use case: what is printed never repeats it, because the output of a console
     * ends up in logs no erasure reaches.
     */
    private function eraseTheOneAsked(SymfonyStyle $io, InputInterface $input): int
    {
        try {
            $address = Email::from($this->readAddress($io, $input));
        } catch (InvalidEmail) {
            $this->fail($io, 'No email address could be read.');

            return Command::INVALID;
        }

        $io->writeln('Identity subject: whoever has the address given');

        return $this->preflight($io, $input) ?? $this->attempt(
            $io,
            fn () => $this->eraseWhoeverHas($io, $address),
        );
    }

    /**
     * Hidden, as a password is, so it stays on no screen and in no recording of one. A run that cannot be asked reads a
     * line of what is piped to it, and waits for nobody at a terminal.
     */
    private function readAddress(SymfonyStyle $io, InputInterface $input): string
    {
        if ($input->isInteractive()) {
            try {
                $answer = $io->askHidden('Email address of the subject (it is not shown)');
            } catch (RuntimeException) {
                return '';
            }

            return \is_string($answer) ? $answer : '';
        }

        $stream = ($input instanceof StreamableInputInterface ? $input->getStream() : null) ?? STDIN;

        return \stream_isatty($stream) ? '' : \trim((string) \fgets($stream));
    }

    private function eraseWhoeverHas(SymfonyStyle $io, #[SensitiveParameter] Email $address): void
    {
        $result = $this->eraseByAddress->execute($address);

        if (null !== $result->subjectId && $result->erasure instanceof FulfilIdentityErasureResult) {
            $this->reportErasure($io, $result->subjectId, $result->erasure);

            return;
        }

        if (0 === $result->invitationsDeleted) {
            $io->warning(
                'Nothing found: no account has the address and no organization has a pending invitation to it. Check '
                . 'the spelling, which was not shown.',
            );

            return;
        }

        $io->success(\sprintf(
            'No account has the address. Pending invitations to it that ended: %d.',
            $result->invitationsDeleted,
        ));
    }

    /**
     * The chain as the operator reads it, shared by the prompt, the help and the "nothing to erase" notice so
     * none of them can name a different set of links than the result reports.
     */
    private function categories(): string
    {
        return \implode(self::CATEGORY_SEPARATOR, FulfilIdentityErasureResult::ERASED_CATEGORIES);
    }

    /**
     * One figure per entry of {@see FulfilIdentityErasureResult::ERASED_CATEGORIES}, in the map's order — a
     * presentation order, not the order the chain runs in. The value is read by the map's key, so a property
     * the map gains is reported the moment it is labelled, and one the map loses stops being reported.
     *
     * A label with no matching property prints `n/a` rather than raising: this runs after the erasure committed,
     * so an exception here would exit as "attempted and failed" over an erasure that is done. The map and the
     * properties are held equal by `FulfilIdentityErasureResultTest`, which is where that drift goes red.
     */
    private function report(FulfilIdentityErasureResult $result): string
    {
        $values = \get_object_vars($result);
        $figures = [];

        foreach (FulfilIdentityErasureResult::ERASED_CATEGORIES as $property => $label) {
            $value = $values[$property] ?? null;
            $figures[] = \sprintf('%s: %s', $label, match (true) {
                true === $value => 'yes',
                false === $value => 'no',
                null === $value => 'n/a',
                $value instanceof ErasedPersonReferences => $this->perHolder($value),
                default => \var_export($value, true),
            });
        }

        return \implode(self::CATEGORY_SEPARATOR, $figures);
    }

    /**
     * The total, then each module's own count under the word it names itself by. The words come from the
     * modules, so an operator can check one module's part and this command lists none of them.
     */
    private function perHolder(ErasedPersonReferences $references): string
    {
        $parts = [];

        foreach ($references->byHolder() as $holder => $count) {
            $parts[] = \sprintf('%s %d', $holder, $count);
        }

        return [] === $parts
            ? (string) $references->total()
            : \sprintf('%d (%s)', $references->total(), \implode(' + ', $parts));
    }

    /**
     * The operator acts for every organization and has to know where to take the role away. An administrator refused
     * over HTTP is never told of another organization.
     *
     * @return list<string>
     */
    private function administeredBy(string $userId): array
    {
        return \array_keys(\array_filter(
            $this->memberships->allOf($userId),
            static fn (MembershipStanding $standing): bool => $standing->holdsAdministration(),
        ));
    }

    /**
     * @param Closure(): void $erase
     */
    private function attempt(SymfonyStyle $io, Closure $erase): int
    {
        try {
            $erase();
        } catch (AdministratorErasureRequiresDemotion $refusal) {
            $this->fail(
                $io,
                \sprintf('Erasure refused: %s', $refusal->title()),
                \sprintf(
                    'Subject %s holds the role in: %s.',
                    $refusal->userId(),
                    \implode(', ', $this->administeredBy($refusal->userId())),
                ),
            );

            return Command::FAILURE;
        } catch (Throwable $throwable) {
            $this->fail($io, \sprintf('Erasure failed: %s', ThrowableSummary::of($throwable)));

            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }

    /** Why nothing was erased is said under `--quiet` too, on the error output; only `--silent` hides it. */
    private function fail(SymfonyStyle $io, string ...$reasons): void
    {
        if ($io->isQuiet()) {
            $io->getErrorStyle()->writeln($reasons, OutputInterface::VERBOSITY_QUIET);

            return;
        }

        $io->error($reasons);
    }

    private function reportErasure(SymfonyStyle $io, string $userId, FulfilIdentityErasureResult $result): void
    {
        if ($result->erasedAnything()) {
            $io->success(\sprintf('Erased subject %s (%s).', $userId, $this->report($result)));
            $this->sayWhenNoAccountWasNamed($io, $result);

            return;
        }

        $io->warning(\sprintf(
            'Nothing to erase — none of these was left for the subject: %s.',
            $this->categories(),
        ));
    }

    private function sayWhenNoAccountWasNamed(SymfonyStyle $io, FulfilIdentityErasureResult $result): void
    {
        if ($result->identityErased || 0 === $result->invitationsDeleted) {
            return;
        }

        $io->note(
            'The id named no account, only a pending invitation. To erase the account its address may have, run this '
            . 'again with --by-address.',
        );
    }
}
