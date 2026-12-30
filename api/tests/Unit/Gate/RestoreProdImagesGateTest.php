<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Gate;

use Erpify\Shared\Images\Domain\ImageId;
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
 *
 * @SuppressWarnings("PHPMD.TooManyPublicMethods") one method per state of the archive and the volume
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
            [
                'stop',
                'writers since when',
                'what is live',
                'pg_restore',
                'what is live',
                'drop previews',
                'image-script',
                'roles',
                'replay',
                'what is live',
                'start',
            ],
            $this->orderFromTheStop(),
        );
        $this->assertStringContainsString(
            '-c "DELETE FROM image WHERE origin_id IS NOT NULL"',
            $this->sql(),
            'a wider statement would take the restored logos and avatars with it',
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
        $this->assertForgotten(\basename($this->storedLogo));
    }

    #[Test]
    public function alteredLiveBytesDoNotOutliveTheRowThatIsForgotten(): void
    {
        $stamp = $this->backedUpLogoAndAvatar();
        \unlink($this->directory . '/backups/images-' . $stamp . '.tar');
        \file_put_contents($this->storedLogo, 'altered');

        $this->assertSame(0, $this->restore($stamp, ['IMAGE_ARCHIVE_OVERRIDE' => 'archive_missing'])['exit']);
        $this->assertSame(['avatar bytes'], $this->volumeContents());
    }

    /**
     * A run killed between the two renames, seen before and after a start of the application made the directory again.
     */
    #[Test]
    #[DataProvider('provideAStoreSetAsideByAKilledRunIsTheLiveOneCases')]
    public function aStoreSetAsideByAKilledRunIsTheLiveOne(bool $directoryMadeAgain, bool $stagedStillThere): void
    {
        $stamp = $this->backedUpLogoAndAvatar();
        \unlink($this->directory . '/backups/images-' . $stamp . '.tar');
        \rename($this->directory . '/volume/images', $this->directory . '/volume/.images-replaced');

        if ($directoryMadeAgain) {
            \mkdir($this->directory . '/volume/images');
        }

        if ($stagedStillThere) {
            \mkdir($this->directory . '/volume/.images-restoring');
        }

        $result = $this->restore($stamp, ['IMAGE_ARCHIVE_OVERRIDE' => 'archive_missing']);

        $this->assertSame(0, $result['exit'], $result['output']);
        $this->assertSame(['avatar bytes', 'logo bytes'], $this->volumeContents());
        $this->assertStringNotContainsString('COPY lost_image', $this->sql(), 'no row is forgotten');
    }

    /**
     * @return iterable<string, array{bool, bool}>
     */
    public static function provideAStoreSetAsideByAKilledRunIsTheLiveOneCases(): iterable
    {
        yield 'no live store' => [false, true];
        yield 'an empty live store' => [true, true];
        yield 'an empty live store and nothing staged' => [true, false];
    }

    #[Test]
    public function aDeletionTheBackupRecordedIsNotMistakenForDamage(): void
    {
        $logo = $this->storeImage('logo bytes');
        $gone = ImageId::generate();
        $stamp = $this->backedUp(self::imageRow($logo, 'logo bytes'), self::imageRow($gone, 'deleted meanwhile'));

        $result = $this->restore($stamp);

        $this->assertSame(0, $result['exit'], $result['output']);
        $this->assertSame(['logo bytes'], $this->volumeContents(), 'the list in the archive is not an image');
        $this->assertForgotten($gone->toString());
    }

    #[Test]
    public function aStampWithNoImagesAsksForNoArchive(): void
    {
        $stamp = $this->backedUp();
        \unlink($this->directory . '/backups/images-' . $stamp . '.tar');

        $result = $this->restore($stamp);

        $this->assertSame(0, $result['exit'], $result['output']);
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
        $this->assertSame(['avatar bytes', 'logo bytes'], $this->volumeContents(), 'the live store still had both');
        $this->assertStringNotContainsString('COPY lost_image', $this->sql());
    }

    /**
     * @return iterable<string, array{callable(string): string}>
     */
    public static function provideADamagedArchiveIsRefusedAndTheOverrideRestoresWhatIsIntactCases(): iterable
    {
        yield 'one member altered' => [
            static fn (string $tar): string => \str_replace('logo bytes', 'l0g0 bytes', $tar),
        ];
        yield 'not an archive at all' => [static fn (): string => 'garbage'];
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
    public function aStoreThatCannotBeSwappedHoldsTheStack(): void
    {
        $stamp = $this->backedUpLogoAndAvatar();

        $result = $this->restore($stamp, ['FAKE_IMAGE_SCRIPT_FAILS' => 'mv .images-restoring images']);

        $this->assertNotSame(0, $result['exit']);
        $this->assertNotContains('start', $this->subcommands());
        $this->assertNotContains('replay', $this->orderFromTheStop());
        $this->assertStringContainsString('the image store was not put beside', $result['output']);
    }

    #[Test]
    public function aListThatDoesNotReachTheVolumeIsNotReadAsAnEmptyStore(): void
    {
        $stamp = $this->backedUpLogoAndAvatar();
        \unlink($this->directory . '/backups/images-' . $stamp . '.tar');

        $result = $this->restore($stamp, [
            'IMAGE_ARCHIVE_OVERRIDE' => 'archive_missing',
            'FAKE_IMAGE_STDIN_LOST' => 'ln "$key"',
        ]);

        $this->assertNotSame(0, $result['exit']);
        $this->assertSame(['avatar bytes', 'kept page', 'logo bytes'], $this->volumeContents());
        $this->assertNotContains('start', $this->subcommands());
    }

    #[Test]
    public function bytesThatArriveAlteredOnTheVolumeStopNothing(): void
    {
        $stamp = $this->backedUpLogoAndAvatar();

        $result = $this->restore($stamp, ['FAKE_STAGED_BYTES' => 's/logo bytes/l0g0 bytes/']);

        $this->assertRefusedUntouched($result, 'could not be unpacked intact');
    }

    #[Test]
    public function aFullDiskIsNotReportedAsADamagedArchive(): void
    {
        $stamp = $this->backedUpLogoAndAvatar();

        $reasons = ['FAKE_FREE_HOST_KIB' => 'the lists of images do not fit', 'FAKE_FREE_VOLUME_KIB' => 'no room'];

        foreach ($reasons as $disk => $reason) {
            $result = $this->restore($stamp, [$disk => '1024']);
            $this->assertRefusedUntouched($result, $reason);
            $this->assertStringNotContainsString('IMAGE_ARCHIVE_OVERRIDE', $result['output']);
        }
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

        return $this->backedUp(
            self::imageRow($logo, 'logo bytes'),
            self::imageRow($avatar, 'avatar bytes'),
            self::imageRow($this->storeImage('kept page'), 'kept page', self::DOCUMENT_ID),
        );
    }

    private function backedUp(string ...$imageRows): string
    {
        \file_put_contents($this->directory . '/dump', self::dumpOf(...$imageRows));
        $result = $this->runScript('backup-prod.sh', [], []);
        $this->assertSame(0, $result['exit'], $result['output']);
        $dumps = \glob($this->directory . '/backups/db-*.dump') ?: [];
        $this->assertCount(1, $dumps);
        \unlink($this->directory . '/calls');
        \file_put_contents($this->directory . '/sql', '');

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
     * The exact statements, because a wider DELETE would take rows whose bytes are there.
     */
    private function assertForgotten(string $id): void
    {
        $this->assertStringContainsString(
            "CREATE TEMP TABLE lost_image (id uuid);\nCOPY lost_image FROM stdin;\n" . $id . "\n\\.\n"
            . 'DELETE FROM image USING lost_image WHERE image.id = lost_image.id;',
            $this->sql(),
        );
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
                \str_starts_with($call, 'ps -a ') => 'writers since when',
                \str_contains($call, 'DROP SCHEMA') => 'pg_restore',
                \str_contains($call, 'psql -X -q -At') => 'what is live',
                \str_contains($call, 'DELETE FROM image') => 'drop previews',
                \str_contains($call, 'database:roles:assert') => 'roles',
                \str_contains($call, 'replay-ledger') => 'replay',
                'run image-script' === $call => 'image-script',
                default => 'other',
            };
        }

        return \array_slice($order, (int) \array_search('stop', $order, true));
    }
}
