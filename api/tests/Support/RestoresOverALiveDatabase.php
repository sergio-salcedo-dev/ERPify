<?php

declare(strict_types=1);

namespace Erpify\Tests\Support;

use Override;

/**
 * Runs `scripts/deploy/restore-prod.sh` over two databases that are two files the fake `psql` answers with: the one it
 * replaces and the one of the dump.
 *
 * @phpstan-require-extends ProdBackupScriptTestCase
 */
trait RestoresOverALiveDatabase
{
    private const string PERSON = '019b0000-0000-7000-8000-0000000000a1';

    private const string OTHER = '019b0000-0000-7000-8000-0000000000a2';

    private const string FIRST = '019b0000-0000-7000-8000-0000000000f1';

    private const string SECOND = '019b0000-0000-7000-8000-0000000000f2';

    private const string ORGANIZATIONS = 'organization ' . self::FIRST . ' - First' . "\n"
        . 'organization ' . self::SECOND . ' - Second';

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();
        \file_put_contents($this->directory . '/backups/db-S1.dump', self::dumpOf());
        self::shell(['tar', '-cf', $this->directory . '/backups/images-S1.tar', '-T', '/dev/null']);
    }

    /**
     * @param array<string, string> $environment
     *
     * @return array{exit: int, output: string}
     */
    private function restoreWithAnErasedAccount(array $environment = []): array
    {
        $this->access('live', [self::ORGANIZATIONS]);
        $this->access('of-the-dump', [self::ORGANIZATIONS, 'account ' . self::PERSON . ' - ACTIVE']);

        return $this->restore($environment);
    }

    /**
     * @param list<string> $rows with spaces for the tabs, and `_` for a space
     */
    private function access(string $database, array $rows, string $latest = '2026-12-01'): void
    {
        \file_put_contents(
            $this->directory . '/access/' . $database,
            \strtr(\implode("\n", ['latest ' . $latest, ...$rows, 'end']), [' ' => "\t", '_' => ' ']) . "\n",
        );
    }

    private function unreadable(string $database): void
    {
        \file_put_contents($this->directory . '/access/' . $database, "account\t" . self::PERSON . "\t-\tACTIVE\n");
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

    private function list(): string
    {
        return (string) \file_get_contents($this->listPath());
    }

    private function listPath(): string
    {
        return $this->directory . '/backups/undone-S1.txt';
    }

    /**
     * The only file with what an earlier restore did not get to list.
     */
    private function unlisted(): string
    {
        $files = \glob($this->directory . '/backups/undone-unlisted-*.txt') ?: [];
        $this->assertCount(1, $files);

        return $files[0];
    }

    private function statePath(): string
    {
        return $this->directory . '/backups/.restore-live-state';
    }
}
