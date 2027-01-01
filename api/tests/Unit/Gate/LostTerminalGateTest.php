<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Gate;

use Erpify\Tests\Support\ProdBackupScriptTestCase;
use Erpify\Tests\Support\RestoresOverALiveDatabase;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * The scripts that stop what serves or works (`restore-prod.sh`, `deploy.sh`) bring it back when nobody can read them
 * any more: a session that drops, a pager that quits.
 *
 * **What a green does not prove.** That the real `docker compose` ends well when its own output has nowhere to go: the
 * scripts read it for it, which is what keeps that from being asked.
 *
 * @internal
 */
#[CoversNothing]
final class LostTerminalGateTest extends ProdBackupScriptTestCase
{
    use RestoresOverALiveDatabase;

    private const string STARTED = 'start php messenger_worker scheduler_worker';

    /** A pipe whose reader the fake docker or make ends when it is asked for FAKE_READER_LOST_AT. */
    private const string INTO_A_PIPE = <<<'SH'
        mkfifo "$BACKUP_DIR/pipe"
        cat "$BACKUP_DIR/pipe" > /dev/null &
        echo "$!" > "$FAKE_READER"
        bash "$@" > "$BACKUP_DIR/pipe" 2>&1
        SH;

    #[Test]
    #[DataProvider('provideARestoreNobodyReadsFinishesCases')]
    public function aRestoreNobodyReadsFinishes(string $lostAt): void
    {
        $this->plantAnErasedAccount();

        $result = $this->runScript('restore-prod.sh', ['S1'], ['FAKE_READER_LOST_AT' => $lostAt], self::INTO_A_PIPE);

        $this->assertSame(0, $result['exit']);
        $this->assertStringContainsString('account ' . self::PERSON, $this->list());
        $this->assertFileDoesNotExist($this->statePath());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideARestoreNobodyReadsFinishesCases(): iterable
    {
        yield 'since the writers stopped' => [' stop '];
        yield 'since the database was replaced' => ['DROP SCHEMA'];
        yield 'since the ledger was replayed' => ['replay-ledger'];
    }

    #[Test]
    #[DataProvider('provideARestoreThatOwesNobodyOpensWithNobodyReadingCases')]
    public function aRestoreThatOwesNobodyOpensWithNobodyReading(string $lostAt): void
    {
        $result = $this->runScript('restore-prod.sh', ['S1'], ['FAKE_READER_LOST_AT' => $lostAt], self::INTO_A_PIPE);

        $this->assertSame(0, $result['exit']);
        $this->assertContains(self::STARTED, $this->calls());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideARestoreThatOwesNobodyOpensWithNobodyReadingCases(): iterable
    {
        yield 'since the writers stopped' => [' stop '];
        yield 'since the ledger was replayed' => ['replay-ledger'];
        yield 'since the writers started' => [' start '];
    }

    #[Test]
    public function aRestoreWithNoOutputAtAllFinishes(): void
    {
        $this->plantAnErasedAccount();

        $result = $this->runScript('restore-prod.sh', ['S1'], [], 'bash "$@" >&- 2>&-');

        $this->assertSame(0, $result['exit']);
        $this->assertStringContainsString('account ' . self::PERSON, $this->list());
    }

    #[Test]
    public function aRestoreWhoseSessionDropsFinishes(): void
    {
        $result = $this->restoreWithAnErasedAccount(['FAKE_COMPARISON_SIGNAL' => 'HUP']);

        $this->assertSame(0, $result['exit'], $result['output']);
        $this->assertStringContainsString('account ' . self::PERSON, $this->list());
    }

    /** It rolled back, so the writers are owed whoever reads the reason. */
    #[Test]
    public function aRestoreThatFailsWithNobodyReadingStartsTheWriters(): void
    {
        $result = $this->runScript(
            'restore-prod.sh',
            ['S1'],
            ['FAKE_READER_LOST_AT' => 'DROP SCHEMA', 'FAKE_PGRESTORE_EXIT' => '1'],
            self::INTO_A_PIPE,
        );

        $this->assertSame(1, $result['exit']);
        $this->assertContains(self::STARTED, $this->calls());
    }

    #[Test]
    #[DataProvider('provideADeploymentNobodyReadsStartsTheWorkersCases')]
    public function aDeploymentNobodyReadsStartsTheWorkers(string $lostAt, string $failsAt, int $exit): void
    {
        $this->plantAMake();

        $result = $this->runScript(
            'deploy.sh',
            ['--simple'],
            ['DEPLOY_ENV' => 'ci', 'FAKE_READER_LOST_AT' => $lostAt, 'FAKE_MAKE_FAILS_AT' => $failsAt],
            self::INTO_A_PIPE,
        );

        $this->assertSame($exit, $result['exit']);
        $this->assertSame('docker.workers.start ENV=ci', \array_last($this->calls()));
    }

    /**
     * @return iterable<string, array{string, string, int}>
     */
    public static function provideADeploymentNobodyReadsStartsTheWorkersCases(): iterable
    {
        yield 'since the workers stopped' => ['docker.workers.stop', 'nowhere', 0];
        yield 'since the migrations ran' => ['db.migrate', 'nowhere', 0];
        yield 'and a step fails' => ['sf.cache.warmup', 'sf.cache.warmup', 2];
    }

    private function plantAnErasedAccount(): void
    {
        $this->access('live', [self::ORGANIZATIONS, 'account ' . self::OTHER . ' - ACTIVE']);
        $this->access('of-the-dump', [self::ORGANIZATIONS, 'account ' . self::PERSON . ' - ACTIVE']);
    }

    /** It prints, as the real one does, and like it fails when that cannot be written. */
    private function plantAMake(): void
    {
        $make = $this->directory . '/bin/make';
        \file_put_contents($make, <<<'SH'
            #!/usr/bin/env bash
            echo "$*" >> "$FAKE_CALLS"
            if [[ "$*" == *"$FAKE_READER_LOST_AT"* ]]; then
              kill "$(cat "$FAKE_READER")" 2> /dev/null
              while kill -0 "$(cat "$FAKE_READER")" 2> /dev/null; do sleep 0.05; done
            fi
            [[ "$*" != *"$FAKE_MAKE_FAILS_AT"* ]] || exit 2
            echo done || exit 1
            SH);
        \chmod($make, 0o755);
    }
}
