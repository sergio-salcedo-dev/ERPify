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
    private const array ORDER = ['stop', 'pg_restore', 'run roles', 'run replay', 'run set-override', 'start'];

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
            self::ORDER,
            \array_values(\array_intersect($this->kinds(), self::ORDER)),
        );
        $this->assertContains(
            'run --rm --no-deps -T php php bin/console documents:erasure:set-override ledger_lost',
            $this->calls(),
        );
    }

    /**
     * The one-off container migrates the restored database and gives it its roles before it runs anything, so what
     * stops it there is not the ledger's, and accepting the loss of a ledger that was never read would start the
     * writers over it.
     */
    #[Test]
    public function aSchemaOrARoleThatIsRefusedHoldsTheStackAndIsNotTheLedgers(): void
    {
        $result = $this->restore(['FAKE_ROLES_EXIT' => '1', 'ERASURE_LEDGER_OVERRIDE' => 'ledger_lost']);

        $this->assertNotSame(0, $result['exit']);
        $this->assertSame(['stop', 'pg_restore', 'run roles'], \array_values(
            \array_intersect($this->kinds(), self::ORDER),
        ));
        $this->assertStringContainsString('the schema or the database roles were refused', $result['output']);
        $this->assertStringNotContainsString('ERASURE_LEDGER_OVERRIDE', $result['output']);
        $this->assertStringNotContainsString('ledger could not', $result['output']);
    }

    /**
     * The grants of the dump name roles this server may not have, and its owners likewise: one that is missing would
     * roll the whole restore back.
     */
    #[Test]
    public function neitherOwnersNorGrantsAreTakenFromTheDump(): void
    {
        $this->assertSame(0, $this->restore([])['exit']);
        $restores = \array_values(\array_filter(
            $this->calls(),
            static fn (string $call): bool => \str_contains($call, 'pg_restore --clean'),
        ));

        $this->assertCount(1, $restores);
        $this->assertStringContainsString(' --no-owner ', $restores[0]);
        $this->assertStringContainsString(' --no-privileges ', $restores[0]);
    }

    /**
     * A dump older than a view does not drop it, and the table it reads could then not be dropped either. In the
     * transaction of the restore, so one that rolls back keeps them.
     */
    #[Test]
    public function theViewsGoInsideTheTransactionOfTheRestore(): void
    {
        $this->assertSame(0, $this->restore([])['exit']);

        $this->assertCount(1, \array_filter(
            $this->calls(),
            static fn (string $call): bool => \str_contains($call, 'pg_restore --clean')
                && \str_contains($call, 'DROP VIEW IF EXISTS')
                && \str_contains($call, '"BEGIN;" "$DROP_VIEWS"'),
        ));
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
                \str_contains($call, 'pg_restore --clean') => 'pg_restore',
                \str_contains($call, 'database:roles:assert') => 'run roles',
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
