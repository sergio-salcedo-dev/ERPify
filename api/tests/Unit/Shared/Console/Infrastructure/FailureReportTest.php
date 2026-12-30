<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Shared\Console\Infrastructure;

use Erpify\Shared\Console\Infrastructure\FailureReport;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * @internal
 */
#[CoversClass(FailureReport::class)]
final class FailureReportTest extends TestCase
{
    /**
     * @param OutputInterface::VERBOSITY_* $verbosity
     */
    #[DataProvider('provideEveryReasonIsSaidWhereItIsReadCases')]
    #[Test]
    public function everyReasonIsSaidWhereItIsRead(int $verbosity, string $displayed, string $onError): void
    {
        $command = new Command('fails');
        $command->setCode(static function (InputInterface $input, OutputInterface $output): int {
            FailureReport::say(new SymfonyStyle($input, $output), 'The first.', 'The second.');

            return Command::FAILURE;
        });
        $command->setApplication(new Application());

        $tester = new CommandTester($command);
        $tester->execute([], ['verbosity' => $verbosity, 'capture_stderr_separately' => true]);

        $this->assertStringMatchesFormat($displayed, $tester->getDisplay());
        $this->assertSame($onError, $tester->getErrorOutput());
    }

    /**
     * @return iterable<string, array{OutputInterface::VERBOSITY_*, string, string}>
     */
    public static function provideEveryReasonIsSaidWhereItIsReadCases(): iterable
    {
        yield 'watched' => [OutputInterface::VERBOSITY_NORMAL, '%AThe first.%AThe second.%A', ''];
        yield 'quiet' => [OutputInterface::VERBOSITY_QUIET, '', "The first.\nThe second.\n"];
        yield 'silent' => [OutputInterface::VERBOSITY_SILENT, '', ''];
    }
}
