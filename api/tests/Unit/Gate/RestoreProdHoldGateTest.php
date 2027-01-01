<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Gate;

use Erpify\Tests\Support\ProdBackupScriptTestCase;
use Erpify\Tests\Support\RepositoryRoot;
use Erpify\Tests\Support\RestoresOverALiveDatabase;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Process;

/**
 * A complete restore leaves the application closed unless it can say that nobody is back: `restore-prod.sh` decides it
 * and `open-prod.sh` is the way out of it, which every `make` target that starts the production stack asks first.
 *
 * **What a green does not prove.** That nobody runs `docker compose up` or `start` by hand, which asks nobody, or that
 * whoever deletes a list has dealt with it.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.TooManyPublicMethods") one method per reason to stay closed, and per way out
 */
#[CoversNothing]
final class RestoreProdHoldGateTest extends ProdBackupScriptTestCase
{
    use RestoresOverALiveDatabase;

    private const string STARTED = 'start php messenger_worker scheduler_worker';

    private const string OPENED = 'up --detach --no-build php messenger_worker scheduler_worker';

    #[Test]
    public function aRestoreThatBringsSomebodyBackLeavesTheApplicationClosedAndSaysHowToOpenIt(): void
    {
        $result = $this->restoreWithAnErasedAccount();

        $this->assertSame(0, $result['exit'], $result['output']);
        $this->assertNotContains(self::STARTED, $this->calls());
        $this->assertFileExists($this->holdPath());
        $this->assertStringContainsString('THE APPLICATION IS CLOSED', $result['output']);
        $this->assertStringContainsString($this->listPath(), $result['output']);
        $this->assertStringContainsString($this->openingCommand(), $result['output']);
        $this->assertStringContainsString('run --rm --no-deps -T php php bin/console', $result['output']);
        $this->assertStringNotContainsString('RECOVERY MODE', $result['output'], 'another restore is not the way out');
    }

    #[Test]
    public function aRestoreThatBringsNobodyBackOpensTheApplication(): void
    {
        $result = $this->restore([]);

        $this->assertSame(0, $result['exit'], $result['output']);
        $this->assertContains(self::STARTED, $this->calls());
        $this->assertFileDoesNotExist($this->holdPath());
        $this->assertStringNotContainsString('CLOSED', $result['output']);
    }

    /** @param list<string>|null $live */
    #[Test]
    #[DataProvider('provideARestoreThatCannotSayWhoIsBackStaysClosedCases')]
    public function aRestoreThatCannotSayWhoIsBackStaysClosed(?array $live, bool $dumpIsReadable): void
    {
        null === $live ? $this->unreadable('live') : $this->access('live', $live);
        $dumpIsReadable ?: $this->unreadable('of-the-dump');

        $result = $this->restore(['LIVE_STATE_OVERRIDE' => 'live_unreadable', 'FAKE_ACCESS_EXIT' => '3']);

        $this->assertSame(0, $result['exit'], $result['output']);
        $this->assertNotContains(self::STARTED, $this->calls());
        $this->assertStringContainsString($this->openingCommand(), $result['output']);
    }

    /**
     * @return iterable<string, array{list<string>|null, bool}>
     */
    public static function provideARestoreThatCannotSayWhoIsBackStaysClosedCases(): iterable
    {
        yield 'the replaced database was not read' => [null, true];
        yield 'it was empty' => [[], true];
        yield 'it was of others' => [['organization ' . self::OTHER . ' - Rehearsal'], true];
        yield 'the restored one cannot be read' => [[self::ORGANIZATIONS], false];
    }

    /** The same dump twice finds itself live, and nothing differs. */
    #[Test]
    #[DataProvider('provideRunningTheRestoreAgainDoesNotOpenTheApplicationCases')]
    public function runningTheRestoreAgainDoesNotOpenTheApplication(bool $listed): void
    {
        $listed ? $this->restoreWithAnErasedAccount() : $this->restoreOverAnEmptyDatabase();

        $result = $this->restore([]);

        $this->assertSame(0, $result['exit'], $result['output']);
        $this->assertStringContainsString('Nothing differs', $result['output']);
        $this->assertNotContains(self::STARTED, $this->calls());
        $this->assertFileExists($this->holdPath());
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function provideRunningTheRestoreAgainDoesNotOpenTheApplicationCases(): iterable
    {
        yield 'with the list of the first one there' => [true];
        yield 'when the first one could make none' => [false];
    }

    #[Test]
    public function aListOfAnEarlierRestoreKeepsTheApplicationClosed(): void
    {
        \touch($this->directory . '/backups/undone-S0.txt');

        $this->assertSame(0, $this->restore([])['exit']);

        $this->assertNotContains(self::STARTED, $this->calls());
    }

    #[Test]
    public function aRunInterruptedBeforeItsListStaysClosedAndIsRunAgain(): void
    {
        $result = $this->restoreWithAnErasedAccount(['FAKE_COMPARISON_SIGNAL' => 'INT']);

        $this->assertSame(130, $result['exit'], $result['output']);
        $this->assertNotContains(self::STARTED, $this->calls());
        $this->assertStringContainsString('RECOVERY MODE', $result['output']);
        $this->assertOpeningIsRefused('did not finish');

        $this->assertSame(0, $this->restore([])['exit']);
        $this->assertStringContainsString('account ' . self::PERSON, $this->list());
    }

    /** It leaves no message, so what it was doing has to be on the disk before it does it. */
    #[Test]
    public function aRunKilledInsideTheRestoreIsRememberedAsHeld(): void
    {
        try {
            $this->restoreWithAnErasedAccount(['FAKE_PGRESTORE_SIGNAL' => 'KILL']);
            $this->fail('the restore was not killed');
        } catch (ProcessSignaledException) {
            $this->assertFileExists($this->holdPath());
        }

        $this->assertOpeningIsRefused('did not finish');
        $this->assertSame(1, $this->open(['--check'])['exit']);
    }

    /** @param array<string, string> $environment */
    #[Test]
    #[DataProvider('provideARestoreThatChangedNothingHoldsNothingCases')]
    public function aRestoreThatChangedNothingHoldsNothing(array $environment): void
    {
        $this->assertNotSame(0, $this->restore($environment)['exit']);

        $this->assertContains(self::STARTED, $this->calls());
        $this->assertFileDoesNotExist($this->holdPath());
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function provideARestoreThatChangedNothingHoldsNothingCases(): iterable
    {
        yield 'pg_restore rolled back' => [['FAKE_PGRESTORE_EXIT' => '1']];
    }

    #[Test]
    public function aRestoreThatRollsBackOverAClosedApplicationLeavesItClosed(): void
    {
        $this->restoreWithAnErasedAccount();

        $this->assertNotSame(0, $this->restore(['FAKE_PGRESTORE_EXIT' => '1'])['exit']);

        $this->assertNotContains(self::STARTED, $this->calls());
        $this->assertFileExists($this->holdPath());
    }

    #[Test]
    public function theApplicationIsNotOpenedWhileAListIsThere(): void
    {
        $this->restoreWithAnErasedAccount();

        $this->assertOpeningIsRefused($this->listPath());
    }

    #[Test]
    public function theApplicationOpensOnceTheListIsDeleted(): void
    {
        $this->restoreWithAnErasedAccount();
        \unlink($this->listPath());

        $result = $this->open();

        $this->assertSame(0, $result['exit'], $result['output']);
        $this->assertContains(self::OPENED, $this->calls());
        $this->assertFileDoesNotExist($this->holdPath());
        $this->assertSame(0, $this->open(['--check'])['exit']);
    }

    /** Nothing is left to delete, and somebody has to have said so. */
    #[Test]
    public function aRestoreWithNoListIsOpenedWithTheCommandAlone(): void
    {
        $this->restoreOverAnEmptyDatabase();

        $this->assertSame(0, $this->open()['exit']);

        $this->assertContains(self::OPENED, $this->calls());
    }

    #[Test]
    public function recoveryModeIsNotOpened(): void
    {
        $this->restoreWithAnErasedAccount(['FAKE_REPLAY_EXIT' => '1']);

        $this->assertOpeningIsRefused('did not finish');
    }

    #[Test]
    public function anApplicationThatDoesNotStartIsStillHeld(): void
    {
        $this->restoreOverAnEmptyDatabase();

        $this->assertNotSame(0, $this->open([], ['FAKE_START_EXIT' => '1'])['exit']);

        $this->assertFileExists($this->holdPath());
    }

    /** It is not the way to start a stack somebody stopped for another reason. */
    #[Test]
    public function withNoRestoreHoldingItNothingIsStarted(): void
    {
        $result = $this->open();

        $this->assertNotSame(0, $result['exit']);
        $this->assertStringContainsString('No restore', $result['output']);
        $this->assertNotContains(self::OPENED, $this->calls());
    }

    #[Test]
    #[DataProvider('provideNoTargetThatStartsProductionGoesPastTheHoldCases')]
    public function noTargetThatStartsProductionGoesPastTheHold(string $target): void
    {
        $root = (string) RepositoryRoot::path();
        $process = new Process(['make', '-n', '-C', $root, $target, 'ENV=prod', 'COMPOSE_PROJECT_NAME=backup-test']);
        $process->mustRun();

        $plan = $process->getOutput();
        $asks = \strpos($plan, 'open-prod.sh --check');
        $this->assertIsInt($asks, $plan);
        $this->assertSame(1, \preg_match('/ (up|start|restart)\b/', $plan, $starts, PREG_OFFSET_CAPTURE), $plan);
        $this->assertLessThan($starts[0][1], $asks);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideNoTargetThatStartsProductionGoesPastTheHoldCases(): iterable
    {
        foreach (
            [
                'docker.up',
                'docker.up.wait',
                'docker.up.wait.no-build',
                'docker.up.wait.no-build.api',
                'docker.workers.start',
                'docker.restart',
            ] as $target
        ) {
            yield $target => [$target];
        }
    }

    /** A list is what the application is closed for, and nobody has dealt with it because it is old. */
    #[Test]
    public function aBackupKeepsTheListsOfAClosedApplication(): void
    {
        \file_put_contents($this->directory . '/dump', self::dumpOf());
        $this->restoreWithAnErasedAccount();
        \touch($this->listPath(), \time() - 16 * 86400);

        $this->assertSame(0, $this->runScript('backup-prod.sh', [], ['RETENTION_DAYS' => '14'])['exit']);

        $this->assertFileExists($this->listPath());
    }

    private function restoreOverAnEmptyDatabase(): void
    {
        $this->access('live', []);
        $this->assertSame(0, $this->restore([])['exit']);
    }

    private function assertOpeningIsRefused(string $why): void
    {
        $result = $this->open();

        $this->assertNotSame(0, $result['exit']);
        $this->assertStringContainsString($why, $result['output']);
        $this->assertNotContains(self::OPENED, $this->calls());
    }

    /**
     * @param list<string>          $arguments
     * @param array<string, string> $environment
     *
     * @return array{exit: int, output: string}
     */
    private function open(array $arguments = [], array $environment = []): array
    {
        return $this->runScript('open-prod.sh', $arguments, $environment);
    }

    private function holdPath(): string
    {
        return $this->directory . '/backups/.restore-held';
    }

    private function openingCommand(): string
    {
        return \sprintf(
            'BACKUP_DIR=%1$s/backups PROD_ENV_FILE=%1$s/env COMPOSE_PROJECT_NAME=backup-test make restore.open',
            $this->directory,
        );
    }
}
