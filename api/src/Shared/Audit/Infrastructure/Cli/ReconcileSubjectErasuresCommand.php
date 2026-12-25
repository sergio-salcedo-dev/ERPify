<?php

declare(strict_types=1);

namespace Erpify\Shared\Audit\Infrastructure\Cli;

use Erpify\Shared\Audit\Application\CorrelatedErasureEntries;
use Erpify\Shared\Audit\Application\SubjectErasureReconciler;
use Override;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Verifies GDPR subject-erasure integrity: every destroyed encryption key must have a matching
 * `GDPR_SUBJECT_ERASED` audit entry, and no anonymised or evidence row may keep a correlation id. Exits non-zero
 * when either divergence exists, so it is usable on demand by an operator and as a cron / monitoring / CI check
 * (the standing "job" the ADR anticipates); the daily schedule logs the same finding.
 */
#[AsCommand(
    name: 'audit:gdpr:reconcile-erasures',
    description: 'Verify each crypto-shredded subject has its evidence and no erased audit row a correlation id',
)]
final class ReconcileSubjectErasuresCommand extends Command
{
    public function __construct(
        private readonly SubjectErasureReconciler $reconciler,
        private readonly CorrelatedErasureEntries $correlatedEntries,
    ) {
        parent::__construct();
    }

    #[Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $evidenced = $this->everyDestroyedKeyIsEvidenced($io);
        $uncorrelated = $this->noErasedRowIsCorrelated($io);

        return $evidenced && $uncorrelated ? Command::SUCCESS : Command::FAILURE;
    }

    private function everyDestroyedKeyIsEvidenced(SymfonyStyle $io): bool
    {
        $unreconciled = $this->reconciler->unreconciledScopes();

        if ([] === $unreconciled) {
            $io->success('Every destroyed encryption key has a matching GDPR_SUBJECT_ERASED entry.');

            return true;
        }

        $io->error(\sprintf(
            '%d destroyed key(s) without erasure evidence — integrity divergence:',
            \count($unreconciled),
        ));
        $io->listing($unreconciled);

        return false;
    }

    private function noErasedRowIsCorrelated(SymfonyStyle $io): bool
    {
        $correlated = $this->correlatedEntries->count();

        if (0 === $correlated) {
            $io->success('No anonymised or erasure-evidence audit row carries a correlation id.');

            return true;
        }

        $io->error(\sprintf(
            '%d anonymised or erasure-evidence audit row(s) still carry a correlation id — each can be joined to '
            . 'the logs of the request that wrote it.',
            $correlated,
        ));

        return false;
    }
}
