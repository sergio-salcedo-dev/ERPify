<?php

declare(strict_types=1);

namespace Erpify\Shared\Console\Infrastructure;

use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Why a command did not do what it was asked. It is said under `--quiet` too, on the error output, because a run nobody
 * watches is the one that needs it; only `--silent` hides it.
 */
final class FailureReport
{
    public static function say(SymfonyStyle $io, string ...$reasons): void
    {
        if ($io->isQuiet()) {
            $io->getErrorStyle()->writeln($reasons, OutputInterface::VERBOSITY_QUIET);

            return;
        }

        $io->error($reasons);
    }
}
