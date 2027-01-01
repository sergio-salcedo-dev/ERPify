<?php

declare(strict_types=1);

namespace Erpify\Tests\Support;

/**
 * A restore that left the application closed, and the script that opens it.
 *
 * @phpstan-require-extends ProdBackupScriptTestCase
 */
trait OpensAClosedApplication
{
    private const string OPENED = 'up --detach --no-build';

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
    private function open(array $arguments = [], array $environment = [], ?string $through = null): array
    {
        return $this->runScript('open-prod.sh', $arguments, $environment, $through);
    }

    private function holdPath(): string
    {
        return $this->directory . '/backups/.restore-held';
    }
}
