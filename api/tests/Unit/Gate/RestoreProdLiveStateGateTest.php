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
        $this->access('of-the-dump', [self::ORGANIZATIONS, 'account ' . self::PERSON . ' ACTIVE']);

        $result = $this->restore([]);

        $this->assertSame(0, $result['exit'], $result['output']);
        $this->assertStringContainsString('could not be compared', $result['output']);
        $this->assertStringNotContainsString(self::PERSON, $result['output']);
        $this->assertFileDoesNotExist($this->listPath());
        $this->assertFileDoesNotExist($this->statePath());
    }

    /**
     * @return iterable<string, list<string>>
     */
    public static function provideADatabaseThatIsNotTheInstallationsIsNotComparedCases(): iterable
    {
        yield 'an empty one' => [];
        yield 'one of others' => ['organization ' . self::OTHER . ' Rehearsal', 'account ' . self::OTHER . ' ACTIVE'];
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
        $this->assertCount(2, $reads);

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
        $this->assertStringContainsString('identity:gdpr:erase-subject ' . self::PERSON, $this->list());
        $this->assertFileDoesNotExist($this->statePath());
    }

    /** Once the application has run over the restored database, what was live before it says nothing of today. */
    #[Test]
    public function whatAnEarlierRunSavedIsNotUsedOnceTheApplicationRanAgain(): void
    {
        $this->assertNotSame(0, $this->restoreWithAnErasedAccount(['FAKE_REPLAY_EXIT' => '1'])['exit']);
        \unlink($this->directory . '/stopped');

        $result = $this->restore([]);

        $this->assertSame(0, $result['exit'], $result['output']);
        $this->assertStringContainsString('is replaced', $result['output']);
        $this->assertFileDoesNotExist($this->listPath());
    }

    #[Test]
    public function aRestoreThatRolledBackKeepsNothing(): void
    {
        $this->assertNotSame(0, $this->restoreWithAnErasedAccount(['FAKE_PGRESTORE_EXIT' => '1'])['exit']);

        $this->assertFileDoesNotExist($this->statePath());
    }

    #[Test]
    public function aRestoredDatabaseThatCannotBeReadStartsTheWritersAndKeepsWhatWasSaved(): void
    {
        $this->access('live', [self::ORGANIZATIONS]);
        $this->unreadable('of-the-dump');

        $result = $this->restore(['FAKE_ACCESS_EXIT' => '3']);

        $this->assertSame(0, $result['exit'], $result['output']);
        $this->assertContains('start php messenger_worker scheduler_worker', $this->calls());
        $this->assertStringContainsString('could not be compared', $result['output']);
        $this->assertStringContainsString($this->statePath(), $result['output']);
        $this->assertFileExists($this->statePath());
    }

    /** They hold ids of people erased since, as the dumps beside them do, and go when those go. */
    #[Test]
    public function aBackupDeletesTheListsAsOldAsTheDumpsItExpires(): void
    {
        \file_put_contents($this->directory . '/dump', self::dumpOf());

        foreach ([$this->listPath(), $this->statePath()] as $file) {
            \touch($file, \time() - 16 * 86400);
        }
        \touch($this->directory . '/backups/undone-S2.txt');

        $this->assertSame(0, $this->runScript('backup-prod.sh', [], ['RETENTION_DAYS' => '14'])['exit']);

        $this->assertFileDoesNotExist($this->listPath());
        $this->assertFileDoesNotExist($this->statePath());
        $this->assertFileExists($this->directory . '/backups/undone-S2.txt');
    }
}
