<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Gate;

use Erpify\Tests\Support\ProdBackupScriptTestCase;
use Override;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * The branch logic of `scripts/deploy/restore-prod.sh` that decides whether the writers come back, driven with a fake
 * `docker` on PATH that records every Compose call and answers each one from a variable: it cannot prove the real
 * stack restores, only that — given what each step answers — the script stops, replays, overrides and restarts in the
 * order the ledger design needs.
 *
 * The cases are the ones the ledger exists for: a failed replay holds the stack (no `start`), a valid override records
 * itself and then starts, an invalid one starts nothing, a replay that passes starts every writer including
 * `scheduler_worker` when Compose lists it, and a `pg_restore` that failed (the database rolled back) restarts the
 * writers like any other failure instead of holding them. Two cases hold them all the same: writers that were already
 * stopped before the run, which an earlier restore may be holding, and a `pg_restore` cut short by a signal, whose
 * transaction may have committed.
 *
 * **What a green does not prove.** The phrases production asks for are typed on a terminal no test here has, so what
 * they compare is untested; that production refuses without `ALLOW_PROD_RESTORE` is tested.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.TooManyPublicMethods") one method per reason to hold or start the writers
 */
#[CoversNothing]
final class RestoreProdRecoveryModeGateTest extends ProdBackupScriptTestCase
{
    private const array ORDER = ['stop', 'pg_restore', 'run replay', 'run set-override', 'start'];

    protected function setUp(): void
    {
        parent::setUp();
        \file_put_contents($this->directory . '/backups/db-S1.dump', self::dumpOf());
        self::shell(['tar', '-cf', $this->directory . '/backups/images-S1.tar', '-T', '/dev/null']);
    }

    #[Test]
    public function aReplayThatFailsWithNoOverrideHoldsTheStack(): void
    {
        $result = $this->restore(['FAKE_REPLAY_EXIT' => '1']);

        $this->assertNotSame(0, $result['exit']);
        $this->assertNotContains('start', $this->subcommands(), 'recovery mode starts nothing');
        $this->assertNotContains('run set-override', $this->kinds());
        $this->assertStringContainsString('RECOVERY MODE', $result['output']);
    }

    #[Test]
    public function aReplayThatFailsWithAValidOverrideRecordsItAndThenStartsEveryWriter(): void
    {
        $result = $this->restore(['FAKE_REPLAY_EXIT' => '1', 'ERASURE_LEDGER_OVERRIDE' => 'ledger_lost']);

        $this->assertSame(0, $result['exit'], $result['output']);
        $this->assertSame(
            ['stop', 'pg_restore', 'run replay', 'run set-override', 'start'],
            \array_values(\array_intersect($this->kinds(), self::ORDER)),
        );
        $this->assertContains(
            'run --rm --no-deps -T php php bin/console documents:erasure:set-override ledger_lost',
            $this->calls(),
        );
    }

    #[Test]
    public function anInvalidOverrideStartsNothingAndRecordsNothing(): void
    {
        $result = $this->restore(['FAKE_REPLAY_EXIT' => '1', 'ERASURE_LEDGER_OVERRIDE' => 'because']);

        $this->assertNotSame(0, $result['exit']);
        $this->assertNotContains('start', $this->subcommands());
        $this->assertNotContains('run set-override', $this->kinds());
    }

    #[Test]
    public function anOverrideThatCannotBeRecordedStartsNothing(): void
    {
        $result = $this->restore([
            'FAKE_REPLAY_EXIT' => '1',
            'ERASURE_LEDGER_OVERRIDE' => 'ledger_corrupt',
            'FAKE_OVERRIDE_EXIT' => '1',
        ]);

        $this->assertNotSame(0, $result['exit']);
        $this->assertNotContains('start', $this->subcommands());
    }

    #[Test]
    public function aReplayThatPassesStartsEveryWriterIncludingTheSchedulerWhenComposeListsIt(): void
    {
        $result = $this->restore(['FAKE_SERVICES' => "php\nmessenger_worker\nscheduler_worker\ndatabase"]);

        $this->assertSame(0, $result['exit'], $result['output']);
        $this->assertContains('start php messenger_worker scheduler_worker', $this->calls());
        $this->assertContains('stop php messenger_worker scheduler_worker', $this->calls());
    }

    #[Test]
    public function aStackWithNoSchedulerStopsAndStartsOnlyTheTwoWriters(): void
    {
        $result = $this->restore(['FAKE_SERVICES' => "php\nmessenger_worker\ndatabase"]);

        $this->assertSame(0, $result['exit'], $result['output']);
        $this->assertContains('start php messenger_worker', $this->calls());
    }

    #[Test]
    public function aPgRestoreThatFailedRestartsTheWritersBecauseTheDatabaseRolledBack(): void
    {
        $result = $this->restore(['FAKE_PGRESTORE_EXIT' => '1']);

        $this->assertNotSame(0, $result['exit']);
        $this->assertContains('start php messenger_worker scheduler_worker', $this->calls());
        $this->assertNotContains('run replay', $this->kinds(), 'nothing to replay over a rolled-back database');
    }

    #[Test]
    public function aRunOverAHeldStackThatFailsInPgRestoreLeavesItHeld(): void
    {
        $this->assertNotSame(0, $this->restore(['FAKE_REPLAY_EXIT' => '1'])['exit']);

        $result = $this->restore(['FAKE_PGRESTORE_EXIT' => '1']);

        $this->assertNotSame(0, $result['exit']);
        $this->assertNotContains('start', $this->subcommands(), 'it rolls back to an un-replayed database');
        $this->assertStringContainsString('the stack was already stopped when this run began', $result['output']);
    }

    #[Test]
    #[DataProvider('provideAnInterruptedPgRestoreHoldsTheStackCases')]
    public function anInterruptedPgRestoreHoldsTheStack(string $signal, string $exit): void
    {
        $result = $this->restore(['FAKE_PGRESTORE_SIGNAL' => $signal, 'FAKE_PGRESTORE_EXIT' => $exit]);

        $this->assertNotSame(0, $result['exit']);
        $this->assertNotContains('start', $this->subcommands(), 'the transaction may have committed');
        $this->assertStringContainsString('the outcome of pg_restore is unknown', $result['output']);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideAnInterruptedPgRestoreHoldsTheStackCases(): iterable
    {
        yield 'SIGTERM, and pg_restore still commits' => ['TERM', '0'];
        yield 'SIGINT, and pg_restore still commits' => ['INT', '0'];
        yield 'SIGTERM, and pg_restore dies of it' => ['TERM', '143'];
    }

    #[Test]
    public function aCompleteRestoreStartsWritersThatWereStoppedBeforeIt(): void
    {
        $this->assertNotSame(0, $this->restore(['FAKE_REPLAY_EXIT' => '1'])['exit']);

        $result = $this->restore([]);

        $this->assertSame(0, $result['exit'], $result['output']);
        $this->assertContains('start php messenger_worker scheduler_worker', $this->calls());
    }

    #[Test]
    public function productionRefusesWithoutItsSecondOptIn(): void
    {
        \file_put_contents($this->directory . '/env', "SERVER_NAME=erp.example.com\n");

        $result = $this->restore([]);

        $this->assertNotSame(0, $result['exit']);
        $this->assertStringContainsString('ALLOW_PROD_RESTORE=1', $result['output']);
        $this->assertNotContains('stop', $this->subcommands());
    }

    /**
     * @param array<string, string> $environment
     *
     * @return array{exit: int, output: string}
     */
    private function restore(array $environment): array
    {
        return $this->runScript('restore-prod.sh', ['S1'], $environment);
    }

    /**
     * @return list<string> a name for each call that matters, in order
     */
    private function kinds(): array
    {
        $kinds = [];

        foreach ($this->calls() as $call) {
            $kinds[] = match (true) {
                \str_contains($call, 'pg_restore -U') => 'pg_restore',
                \str_contains($call, 'replay-ledger') => 'run replay',
                \str_contains($call, 'set-override') => 'run set-override',
                \str_starts_with($call, 'stop ') => 'stop',
                \str_starts_with($call, 'start ') => 'start',
                default => $call,
            };
        }

        return $kinds;
    }
}
