<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Gate;

use Erpify\Tests\Support\ProdBackupScriptTestCase;
use Erpify\Tests\Support\RestoresOverALiveDatabase;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * What `scripts/deploy/restore-prod.sh` keeps of the database it replaces, for how long, and what it does when it
 * cannot read it or has nothing to compare it with.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.TooManyPublicMethods") one method per way of not knowing, and per way a run ends
 */
#[CoversNothing]
final class RestoreProdLiveStateGateTest extends ProdBackupScriptTestCase
{
    use RestoresOverALiveDatabase;

    /**
     * A new host, or a rehearsal with organizations of its own: everybody in the dump would read as erased since.
     */
    #[Test]
    #[DataProvider('provideADatabaseThatIsNotTheInstallationsIsNotComparedCases')]
    public function aDatabaseThatIsNotTheInstallationsIsNotCompared(string ...$live): void
    {
        $this->access('live', \array_values($live));
        $this->access('of-the-dump', [self::ORGANIZATIONS, 'account ' . self::PERSON . ' - ACTIVE']);

        $result = $this->restore([]);

        $this->assertSame(0, $result['exit'], $result['output']);
        $this->assertStringContainsString('could not be compared', $result['output']);
        $this->assertStringNotContainsString(self::PERSON, $result['output']);
        $this->assertFileDoesNotExist($this->listPath());
        $this->assertFileDoesNotExist($this->statePath());

        // Nobody listed it, and it may be of an installation that lost all of its organizations.
        $kept = \glob($this->directory . '/backups/undone-unlisted-*');
        $this->assertIsArray($kept);
        $this->assertCount([] === $live ? 0 : 1, $kept);

        foreach ($kept as $file) {
            $this->assertStringContainsString(self::OTHER, (string) \file_get_contents($file));
        }
    }

    /**
     * @return iterable<string, list<string>>
     */
    public static function provideADatabaseThatIsNotTheInstallationsIsNotComparedCases(): iterable
    {
        yield 'an empty one' => [];
        yield 'one of others' => [
            'organization ' . self::OTHER . ' - Rehearsal',
            'account ' . self::OTHER . ' - ACTIVE',
        ];
    }

    #[Test]
    #[DataProvider('provideALiveDatabaseThatCannotBeReadCases')]
    public function aLiveDatabaseThatCannotBeReadStopsTheRunBeforeAnythingIsDestroyed(string $exit): void
    {
        $this->unreadable('live');

        $result = $this->restore(['FAKE_ACCESS_EXIT' => $exit]);

        $this->assertNotSame(0, $result['exit']);
        $this->assertStringContainsString('LIVE_STATE_OVERRIDE=live_unreadable', $result['output']);
        $this->assertFileDoesNotExist($this->directory . '/restored');
        $this->assertContains('start php messenger_worker scheduler_worker', $this->calls());
        $this->assertFileDoesNotExist($this->statePath());
    }

    #[Test]
    #[DataProvider('provideALiveDatabaseThatCannotBeReadCases')]
    public function aLiveDatabaseThatCannotBeReadIsReplacedWhenThatIsAccepted(string $exit): void
    {
        $this->unreadable('live');

        $result = $this->restore(['FAKE_ACCESS_EXIT' => $exit, 'LIVE_STATE_OVERRIDE' => 'live_unreadable']);

        $this->assertSame(0, $result['exit'], $result['output']);
        $this->assertStringContainsString('could not be compared', $result['output']);
        $this->assertFileDoesNotExist($this->listPath());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideALiveDatabaseThatCannotBeReadCases(): iterable
    {
        yield 'psql refuses' => ['3'];
        yield 'its answer arrives cut' => ['0'];
    }

    /** Without it `psql` goes on after a statement that failed, and exits 0 over a list of nobody that ends whole. */
    #[Test]
    public function aStatementThatFailsIsNotReadAsNobody(): void
    {
        $this->restore([]);

        $reads = \array_filter(
            $this->calls(),
            static fn (string $call): bool => \str_contains($call, 'psql -X -q -At'),
        );
        $this->assertCount(3, $reads);

        foreach ($reads as $read) {
            $this->assertStringContainsString('-v ON_ERROR_STOP=1', $read);
        }
    }

    /** The second run finds the dump where the live database was, and would say that nothing came back. */
    #[Test]
    public function aRunThatFinishesAnEarlierOneComparesWithWhatWasLiveBeforeBoth(): void
    {
        $this->assertNotSame(0, $this->restoreWithAnErasedAccount(['FAKE_REPLAY_EXIT' => '1'])['exit']);
        $this->assertFileExists($this->statePath());
        $this->assertSame('0600', \substr(\sprintf('%o', (int) \fileperms($this->statePath())), -4));

        $result = $this->restore([]);

        $this->assertSame(0, $result['exit'], $result['output']);
        $this->assertStringContainsString('account ' . self::PERSON, $this->list());
        $this->assertFileDoesNotExist($this->statePath());
    }

    /**
     * Once the application may have run over the restored database, what was live before it says nothing of today, and
     * nobody has listed it either.
     */
    #[Test]
    #[DataProvider('provideWhatAnEarlierRunSavedIsSetAsideOnceTheApplicationMayHaveRunCases')]
    public function whatAnEarlierRunSavedIsSetAsideOnceTheApplicationMayHaveRun(string $since): void
    {
        $this->assertNotSame(0, $this->restoreWithAnErasedAccount(['FAKE_REPLAY_EXIT' => '1'])['exit']);
        match ($since) {
            'running' => \unlink($this->directory . '/stopped'),
            'started' => \file_put_contents($this->directory . '/started', "fake-container 2\n"),
            default => \unlink($this->directory . '/started'),
        };

        $result = $this->restore([]);

        $this->assertSame(0, $result['exit'], $result['output']);
        $this->assertFileDoesNotExist($this->listPath());
        $this->assertStringContainsString($this->unlisted(), $result['output']);
        $this->assertStringNotContainsString('Nobody came back', $result['output']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideWhatAnEarlierRunSavedIsSetAsideOnceTheApplicationMayHaveRunCases(): iterable
    {
        yield 'the writers were started by hand' => ['running'];
        yield 'they were started and stopped again' => ['started'];
        yield 'the stack was taken down' => ['down'];
    }

    /** Or the second run reads the dump as what was live, and says that nobody came back. */
    #[Test]
    public function aRunThatFollowsOneWithNoStateDoesNotCompareTheDumpWithItself(): void
    {
        $this->unreadable('live');
        $this->access('of-the-dump', [self::ORGANIZATIONS, 'account ' . self::PERSON . ' - ACTIVE']);
        $first = $this->restore(['LIVE_STATE_OVERRIDE' => 'live_unreadable', 'FAKE_REPLAY_EXIT' => '1']);
        $this->assertNotSame(0, $first['exit']);

        $result = $this->restore([]);

        $this->assertSame(0, $result['exit'], $result['output']);
        $this->assertStringContainsString('could not be compared', $result['output']);
        $this->assertStringNotContainsString('Nobody came back', $result['output']);
        $this->assertFileDoesNotExist($this->statePath());
    }

    #[Test]
    public function anUnknownOverrideIsRefusedBeforeAnythingStops(): void
    {
        $result = $this->restore(['LIVE_STATE_OVERRIDE' => 'live_unreadible']);

        $this->assertNotSame(0, $result['exit']);
        $this->assertStringContainsString('can only be live_unreadable', $result['output']);
        $this->assertNotContains('stop php messenger_worker scheduler_worker', $this->calls());
    }

    /** Or what is stale would be compared as if it were what is live. */
    #[Test]
    public function whatAnEarlierRunSavedStopsTheRunWhenItCannotBeSetAside(): void
    {
        $this->assertNotSame(0, $this->restoreWithAnErasedAccount(['FAKE_REPLAY_EXIT' => '1'])['exit']);
        \unlink($this->directory . '/stopped');
        \unlink($this->directory . '/restored');
        \file_put_contents(
            $this->directory . '/bin/mv',
            <<<'SH'
                #!/bin/sh
                case "$*" in *undone-unlisted*) exit 1 ;; esac
                PATH=/usr/bin:/bin exec mv "$@"
                SH,
        );
        \chmod($this->directory . '/bin/mv', 0o755);

        $result = $this->restore([]);

        $this->assertSame(1, $result['exit'], $result['output']);
        $this->assertStringContainsString('Nothing was changed', $result['output']);
        $this->assertFileDoesNotExist($this->directory . '/restored');
        $this->assertFileExists($this->statePath());
    }

    /** A full disk is not a dead database, and nobody is told to accept the loss of the list for it. */
    #[Test]
    public function aStateThatCannotBeWrittenIsNotCalledADeadDatabase(): void
    {
        \mkdir($this->statePath() . '/live/kept', 0o777, true);

        $result = $this->restore(['LIVE_STATE_OVERRIDE' => 'live_unreadable']);

        $this->assertNotSame(0, $result['exit']);
        $this->assertStringContainsString('is it full?', $result['output']);
        $this->assertStringNotContainsString('LIVE_STATE_OVERRIDE', $result['output']);
        $this->assertFileDoesNotExist($this->directory . '/restored');
        $this->assertContains('start php messenger_worker scheduler_worker', $this->calls());
    }

    #[Test]
    public function aRestoreThatRolledBackKeepsNothing(): void
    {
        $this->assertNotSame(0, $this->restoreWithAnErasedAccount(['FAKE_PGRESTORE_EXIT' => '1'])['exit']);

        $this->assertFileDoesNotExist($this->statePath());
    }

    /** What was live before a restore is not what is live before the next one. */
    #[Test]
    public function aRestoredDatabaseThatCannotBeReadStartsTheWritersAndLeavesWhatWasSavedUnderAnotherName(): void
    {
        $this->access('live', [self::ORGANIZATIONS]);
        $this->unreadable('of-the-dump');

        $result = $this->restore(['FAKE_ACCESS_EXIT' => '3']);

        $this->assertSame(0, $result['exit'], $result['output']);
        $this->assertContains('start php messenger_worker scheduler_worker', $this->calls());
        $this->assertStringContainsString('could not be compared', $result['output']);
        $this->assertFileDoesNotExist($this->statePath());
        $this->assertStringContainsString($this->unlisted(), $result['output']);

        \touch($this->directory . '/stopped');
        \unlink($this->directory . '/started');
        $this->access('live', [self::ORGANIZATIONS]);
        $this->access('of-the-dump', [self::ORGANIZATIONS]);
        $next = $this->restore([]);

        $this->assertStringNotContainsString('Nobody came back', $next['output']);
        $this->assertStringContainsString($this->unlisted(), $next['output']);
    }

    /** The replay is done, so the writers come back, and with them the end of what was saved. */
    #[Test]
    public function aRunInterruptedBeforeItsListLeavesWhatWasSavedUnderAnotherName(): void
    {
        $result = $this->restoreWithAnErasedAccount(['FAKE_COMPARISON_SIGNAL' => 'INT']);

        $this->assertSame(130, $result['exit'], $result['output']);
        $this->assertContains('start php messenger_worker scheduler_worker', $this->calls());
        $this->assertFileDoesNotExist($this->statePath());
        $this->assertFileExists($this->unlisted());
    }

    /** They hold ids of people erased since, as the dumps beside them do, and go when those go. */
    #[Test]
    public function aBackupDeletesTheListsAsOldAsTheDumpsItExpires(): void
    {
        \file_put_contents($this->directory . '/dump', self::dumpOf());
        $unlisted = $this->directory . '/backups/undone-unlisted-2026-12-01_000000.txt';

        foreach ([$this->listPath(), $this->statePath(), $unlisted] as $file) {
            \touch($file, \time() - 16 * 86400);
        }
        \touch($this->directory . '/backups/undone-S2.txt');

        $this->assertSame(0, $this->runScript('backup-prod.sh', [], ['RETENTION_DAYS' => '14'])['exit']);

        $this->assertFileDoesNotExist($this->listPath());
        $this->assertFileDoesNotExist($this->statePath());
        $this->assertFileDoesNotExist($unlisted);
        $this->assertFileExists($this->directory . '/backups/undone-S2.txt');
    }
}
