<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Gate;

use Erpify\Tests\Support\ProdBackupScriptTestCase;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * What `scripts/deploy/restore-prod.sh` leaves in the image store, read off real files: the archive each case restores
 * was made by `backup-prod.sh`. Postgres is faked ({@see ProdBackupScriptTestCase}), so that the restored rows and the
 * restored bytes meet is proven by the drill of `docs/vps-deployment.md`, not here.
 *
 * @internal
 */
#[CoversNothing]
final class RestoreProdImagesGateTest extends ProdBackupScriptTestCase
{
    private const string DOCUMENT_ID = '019b0000-0000-7000-8000-00000000d0c1';

    private string $storedLogo = '';

    #[Test]
    public function theStoreBecomesTheArchivesAndNothingElseSurvives(): void
    {
        $stamp = $this->backedUpLogoAndAvatar();
        \unlink($this->storedLogo);
        $this->storeImage('uploaded after the dump');
        $this->storeImage('a legible page');

        $result = $this->restore($stamp);

        $this->assertSame(0, $result['exit'], $result['output']);
        $this->assertSame(['avatar bytes', 'logo bytes'], $this->volumeContents());
        $this->assertFileExists($this->storedLogo, 'the application finds it where it stored it');
        $this->assertSame(
            ['stop', 'pg_restore', 'drop previews', 'image-script', 'replay', 'start'],
            $this->orderFromTheStop(),
        );
    }

    #[Test]
    public function aStampWithNoArchiveIsRefusedWithNothingStopped(): void
    {
        $stamp = $this->backedUpLogoAndAvatar();
        \unlink($this->directory . '/backups/images-' . $stamp . '.tar');

        $this->assertRefusedUntouched($this->restore($stamp), 'IMAGE_ARCHIVE_OVERRIDE=archive_missing');
        $this->assertRefusedUntouched(
            $this->restore($stamp, ['IMAGE_ARCHIVE_OVERRIDE' => 'archive_incomplete']),
            'IMAGE_ARCHIVE_OVERRIDE=archive_missing',
        );
    }

    #[Test]
    public function theMissingArchiveOverrideKeepsWhatHasARowAndDeletesWhatHasNone(): void
    {
        $stamp = $this->backedUpLogoAndAvatar();
        \unlink($this->directory . '/backups/images-' . $stamp . '.tar');
        \unlink($this->storedLogo);
        $this->storeImage('uploaded after the dump');

        $result = $this->restore($stamp, ['IMAGE_ARCHIVE_OVERRIDE' => 'archive_missing']);

        $this->assertSame(0, $result['exit'], $result['output']);
        $this->assertSame(['avatar bytes'], $this->volumeContents());
        $this->assertStringContainsString('1 image(s) could not be brought back', $result['output']);
        $this->assertSame([\basename($this->storedLogo)], $this->forgottenRows());
    }

    /**
     * @param callable(string): string $damage
     */
    #[Test]
    #[DataProvider('provideADamagedArchiveIsRefusedAndTheOverrideRestoresWhatIsIntactCases')]
    public function aDamagedArchiveIsRefusedAndTheOverrideRestoresWhatIsIntact(callable $damage): void
    {
        $stamp = $this->backedUpLogoAndAvatar();
        $archive = $this->directory . '/backups/images-' . $stamp . '.tar';
        \file_put_contents($archive, $damage((string) \file_get_contents($archive)));

        $this->assertRefusedUntouched($this->restore($stamp), 'IMAGE_ARCHIVE_OVERRIDE=archive_incomplete');

        $result = $this->restore($stamp, ['IMAGE_ARCHIVE_OVERRIDE' => 'archive_incomplete']);

        $this->assertSame(0, $result['exit'], $result['output']);
        $this->assertContains($this->volumeContents(), [['avatar bytes'], ['logo bytes']]);
        $this->assertCount(1, $this->forgottenRows());
    }

    /**
     * @return iterable<string, array{callable(string): string}>
     */
    public static function provideADamagedArchiveIsRefusedAndTheOverrideRestoresWhatIsIntactCases(): iterable
    {
        yield 'one member altered' => [
            static fn (string $tar): string => \str_replace('logo bytes', 'l0g0 bytes', $tar),
        ];
        yield 'cut after its first member' => [static fn (string $tar): string => \substr($tar, 0, 1024 + 512 + 4)];
    }

    #[Test]
    public function aDatabaseThatRolledBackKeepsTheStoreItHad(): void
    {
        $stamp = $this->backedUpLogoAndAvatar();
        $this->storeImage('uploaded after the dump');

        $result = $this->restore($stamp, ['FAKE_PGRESTORE_EXIT' => '1']);

        $this->assertNotSame(0, $result['exit']);
        $this->assertSame(
            ['avatar bytes', 'kept page', 'logo bytes', 'uploaded after the dump'],
            $this->volumeContents(),
        );
        $this->assertContains('start', $this->subcommands());
    }

    #[Test]
    public function aRestoredDatabaseWhoseStoreWasNotPutInPlaceHoldsTheStack(): void
    {
        $stamp = $this->backedUpLogoAndAvatar();

        $result = $this->restore($stamp, ['FAKE_DROP_PREVIEWS_EXIT' => '1']);

        $this->assertNotSame(0, $result['exit']);
        $this->assertNotContains('start', $this->subcommands());
        $this->assertStringContainsString('the image store was not put beside', $result['output']);
        $this->assertSame(0, $this->restore($stamp)['exit'], 'the run is repeatable');
    }

    #[Test]
    public function aVolumeThatCannotTakeTheImagesStopsNothing(): void
    {
        $stamp = $this->backedUpLogoAndAvatar();

        // No volume at the path the container is told: the staging directory cannot be made.
        $result = $this->restore($stamp, ['FAKE_VOLUME' => $this->directory . '/volume/images/absent']);

        $this->assertNotSame(0, $result['exit']);
        $this->assertStringContainsString('Nothing was changed', $result['output']);
        $this->assertNotContains('stop', $this->subcommands());
    }

    private function backedUpLogoAndAvatar(): string
    {
        $logo = $this->storeImage('logo bytes');
        $avatar = $this->storeImage('avatar bytes');
        $this->storedLogo = $this->storedPath($logo);
        \file_put_contents($this->directory . '/dump', self::dumpOf(
            self::imageRow($logo, 'logo bytes'),
            self::imageRow($avatar, 'avatar bytes'),
            self::imageRow($this->storeImage('kept page'), 'kept page', self::DOCUMENT_ID),
        ));
        $result = $this->runScript('backup-prod.sh', [], []);
        $this->assertSame(0, $result['exit'], $result['output']);
        $dumps = \glob($this->directory . '/backups/db-*.dump') ?: [];
        $this->assertCount(1, $dumps);
        \unlink($this->directory . '/calls');

        return \substr(\basename($dumps[0], '.dump'), 3);
    }

    /**
     * @param array<string, string> $environment
     *
     * @return array{exit: int, output: string}
     */
    private function restore(string $stamp, array $environment = []): array
    {
        return $this->runScript('restore-prod.sh', [$stamp], $environment);
    }

    /**
     * @param array{exit: int, output: string} $result
     */
    private function assertRefusedUntouched(array $result, string $remedy): void
    {
        $this->assertNotSame(0, $result['exit']);
        $this->assertStringContainsString($remedy, $result['output']);
        $this->assertNotContains('stop', $this->subcommands());
        $this->assertSame(['avatar bytes', 'kept page', 'logo bytes'], $this->volumeContents());
    }

    /**
     * The ids fed to the statement that deletes the rows of images without bytes.
     *
     * @return list<string>
     */
    private function forgottenRows(): array
    {
        $sql = (string) \file_get_contents($this->directory . '/sql');
        \preg_match('/^COPY lost_image FROM stdin;\n(.*?)\\\\\.$/ms', $sql, $rows);

        return \array_values(\array_filter(\explode("\n", $rows[1] ?? '')));
    }

    /**
     * @return list<string>
     */
    private function orderFromTheStop(): array
    {
        $order = [];

        foreach ($this->calls() as $call) {
            $order[] = match (true) {
                \str_starts_with($call, 'stop ') => 'stop',
                \str_starts_with($call, 'start ') => 'start',
                \str_contains($call, 'pg_restore -U') => 'pg_restore',
                \str_contains($call, 'DELETE FROM image') => 'drop previews',
                \str_contains($call, 'replay-ledger') => 'replay',
                'run image-script' === $call => 'image-script',
                default => 'other',
            };
        }

        return \array_slice($order, (int) \array_search('stop', $order, true));
    }
}
