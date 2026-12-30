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

    private const string ORGANIZATIONS = 'organization ' . self::FIRST . ' First' . "\n"
        . 'organization ' . self::SECOND . ' Second';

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
        $this->access('of-the-dump', [self::ORGANIZATIONS, 'account ' . self::PERSON . ' ACTIVE']);

        return $this->restore($environment);
    }

    /**
     * @param list<string> $rows with spaces for the tabs
     */
    private function access(string $database, array $rows): void
    {
        \file_put_contents(
            $this->directory . '/access/' . $database,
            \str_replace(' ', "\t", \implode("\n", [...$rows, 'end'])) . "\n",
        );
    }

    private function unreadable(string $database): void
    {
        \file_put_contents($this->directory . '/access/' . $database, "account\t" . self::PERSON . "\tACTIVE\n");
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

    private function statePath(): string
    {
        return $this->directory . '/backups/.restore-live-state';
    }
}
