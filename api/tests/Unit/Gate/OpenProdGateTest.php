<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Gate;

use Erpify\Tests\Support\OpensAClosedApplication;
use Erpify\Tests\Support\ProdBackupScriptTestCase;
use Erpify\Tests\Support\RepositoryRoot;
use Erpify\Tests\Support\RestoresOverALiveDatabase;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Process\Process;

/**
 * `open-prod.sh` is the way out of an application a restore left closed ({@see RestoreProdHoldGateTest}), and every
 * `make` target that starts the production stack asks it first.
 *
 * **What a green does not prove.** That nobody runs `docker compose up` or `start` by hand, which asks nobody, or that
 * whoever deletes a list has dealt with it.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.TooManyPublicMethods") one method per way out, and per reason to refuse it
 */
#[CoversNothing]
final class OpenProdGateTest extends ProdBackupScriptTestCase
{
    use OpensAClosedApplication;
    use RestoresOverALiveDatabase;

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

    #[Test]
    public function whatRunsAfterAStartThatFailedIsSaidAndNotThatNobodyCanEnter(): void
    {
        $this->restoreOverAnEmptyDatabase();

        $said = $this->open([], ['FAKE_START_EXIT' => '1'])['output'];

        $this->assertStringContainsString('can already enter', $said);
        $this->assertContains('ps --status running --services', $this->calls());
    }

    /**
     * The first restore was not finished, and the one after it changed nothing. What the first saved is under another
     * name by then, and the list that says so is deleted as the message asks.
     */
    #[Test]
    #[DataProvider('provideARestoreThatWasNotFinishedIsNotOpenedOnceItsListIsGoneCases')]
    public function aRestoreThatWasNotFinishedIsNotOpenedOnceItsListIsGone(bool $afterOneThatWas): void
    {
        if ($afterOneThatWas) {
            $this->restoreOverAnEmptyDatabase();
        }
        $this->restoreWithAnErasedAccount(['FAKE_REPLAY_EXIT' => '1']);
        \file_put_contents($this->directory . '/started', "fake-container later\n");

        $this->assertNotSame(0, $this->restore(['FAKE_PGRESTORE_EXIT' => '1'])['exit']);
        $this->assertFileDoesNotExist($this->statePath());
        \unlink($this->unlisted());

        $this->assertOpeningIsRefused('did not finish');
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function provideARestoreThatWasNotFinishedIsNotOpenedOnceItsListIsGoneCases(): iterable
    {
        yield 'the only one' => [false];
        yield 'over one that made its list' => [true];
    }

    /** The command that takes a stack down is not guarded, and `start` would find nothing to start. */
    #[Test]
    public function aStackThatWasTakenDownIsOpenedWhole(): void
    {
        $this->restoreOverAnEmptyDatabase();

        $result = $this->open([], ['FAKE_DATABASE_DOWN' => '1']);

        $this->assertSame(0, $result['exit'], $result['output']);
        $this->assertContains(self::OPENED, $this->calls());
    }

    #[Test]
    public function theHoldOfOneStackIsNotThatOfAnotherWithTheSameDirectory(): void
    {
        $this->restoreOverAnEmptyDatabase();
        $another = ['COMPOSE_PROJECT_NAME' => 'another'];

        $opened = $this->open([], $another);
        $this->assertNotSame(0, $opened['exit']);
        $this->assertNotContains(self::OPENED, $this->calls());

        $restored = $this->restore($another);
        $this->assertNotSame(0, $restored['exit']);

        $asked = $this->open(['--check'], $another);
        $this->assertSame(0, $asked['exit'], 'it is not what this stack waits for');

        foreach ([$opened, $restored, $asked] as $result) {
            $this->assertStringContainsString("'backup-test'", $result['output']);
        }
        $this->assertFileExists($this->holdPath());
        $this->assertSame(1, $this->open(['--check'])['exit']);
    }

    #[Test]
    public function aPrintedCommandCanBePastedWhateverTheDirectoryIsCalled(): void
    {
        $this->restoreOverAnEmptyDatabase();
        \rename($this->directory . '/backups', $this->directory . '/back ups');

        $result = $this->open(['--check'], ['BACKUP_DIR' => $this->directory . '/back ups']);

        $this->assertStringContainsString('BACKUP_DIR=' . $this->directory . '/back\ ups ', $result['output']);
    }

    #[Test]
    public function aDirectoryNobodyCanReadIsSaidAndHoldsNothing(): void
    {
        $this->restoreOverAnEmptyDatabase();
        \chmod($this->directory . '/backups', 0);

        $result = $this->open(['--check'], through: 'exec setpriv --reuid 65534 --clear-groups bash "$@"');

        \chmod($this->directory . '/backups', 0o700);
        $this->assertSame(0, $result['exit'], $result['output']);
        $this->assertStringContainsString('is not known', $result['output']);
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
                'docker.reset',
            ] as $target
        ) {
            yield $target => [$target];
        }
    }

    #[Test]
    #[DataProvider('provideADeploymentAsksWhetherARestoreHoldsTheApplicationCases')]
    public function aDeploymentAsksWhetherARestoreHoldsTheApplication(string $profile, bool $goesOn): void
    {
        $this->plantAMake();

        $result = $this->runScript(
            'deploy.sh',
            [$profile],
            [
                'DEPLOY_ENV' => 'prod',
                'FAKE_MAKE_FAILS_AT' => 'restore.hold.check',
                'HEALTH_URL' => 'http://127.0.0.1:1',
            ],
        );

        $this->assertNotSame(0, $result['exit'], $result['output']);
        $this->assertSame(
            $goesOn ? ['restore.hold.check', 'prod.env.check'] : ['restore.hold.check'],
            $this->calls(),
        );
        $this->assertSame($goesOn, \str_contains($result['output'], 'Verifying health'));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function provideADeploymentAsksWhetherARestoreHoldsTheApplicationCases(): iterable
    {
        yield 'one that starts the workers stops there' => ['--simple', false];
        yield 'one that only looks says it and looks' => ['--check-only', true];
    }
}
