<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Gate;

use Erpify\Shared\Images\Domain\ImageId;
use Erpify\Tests\Support\ProdBackupScriptTestCase;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * What `scripts/deploy/backup-prod.sh` archives of the image store, and when it refuses to call a backup one. The
 * archive's own bytes are read; Postgres is faked ({@see ProdBackupScriptTestCase}), so nothing here proves a real
 * dump lists its images this way — the drill of `docs/vps-deployment.md` does.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.TooManyPublicMethods") one method per way a backup can go wrong
 */
#[CoversNothing]
final class BackupProdImagesGateTest extends ProdBackupScriptTestCase
{
    private const string DOCUMENT_ID = '019b0000-0000-7000-8000-00000000d0c1';

    #[Test]
    public function theArchiveHoldsTheImagesOfTheDumpAndNeverAPagePreview(): void
    {
        $logo = $this->storeImage('logo bytes');
        $avatar = $this->storeImage('avatar bytes');
        $preview = $this->storeImage('a legible page');
        $this->storeImage('uploaded after the dump');

        $result = $this->backup(
            self::imageRow($logo, 'logo bytes'),
            self::imageRow($preview, 'a legible page', self::DOCUMENT_ID),
            self::imageRow($avatar, 'avatar bytes'),
        );

        $this->assertSame(0, $result['exit'], $result['output']);
        $this->assertSame(['avatar bytes', 'logo bytes'], $this->archivedBytes());
        $this->assertStringContainsString('backup_images=2 backup_images_lost=0', $result['output']);
        $this->assertStringNotContainsString($avatar->toString(), $result['output'], 'an avatar id is personal data');
    }

    #[Test]
    public function theOffsiteHookIsHandedBothArtifacts(): void
    {
        $result = $this->backup();

        $this->assertSame(0, $result['exit'], $result['output']);
        $this->assertSame([$this->artifact('db-*.dump'), $this->artifact('images-*.tar')], $this->offsite());
    }

    #[Test]
    public function anImageDeletedSinceTheDumpIsNotAFailure(): void
    {
        $result = $this->backup(self::imageRow(ImageId::generate(), 'deleted meanwhile'));

        $this->assertSame(0, $result['exit'], $result['output']);
        $this->assertStringContainsString('backup_images=0 backup_images_lost=0', $result['output']);
        $this->assertStringContainsString(
            'FROM image WHERE origin_id IS NULL"',
            $this->sql(),
            'what still lives is asked of every image but the previews',
        );
    }

    #[Test]
    public function aLiveImageWhoseBytesAreGoneFailsTheRunAfterTheRestWentOffsite(): void
    {
        $lost = ImageId::generate();
        $this->liveKeys($lost);

        $result = $this->backup(self::imageRow($lost, 'lost'));

        $this->assertNotSame(0, $result['exit']);
        $this->assertCount(2, $this->offsite(), 'one lost picture must not hold the database back');
        $this->assertStringNotContainsString($lost->toString(), $result['output']);
    }

    #[Test]
    public function aLiveImageWhoseBytesDoNotMatchItsRowFailsTheRun(): void
    {
        $image = $this->storeImage('damaged on disk');
        $this->liveKeys($image);

        $this->assertNotSame(0, $this->backup(self::imageRow($image, 'what was uploaded'))['exit']);
    }

    /**
     * @param array<string, string> $environment
     */
    #[Test]
    #[DataProvider('provideImagesThatCannotBeArchivedDoNotKeepTheDatabaseFromGoingOffsiteCases')]
    public function imagesThatCannotBeArchivedDoNotKeepTheDatabaseFromGoingOffsite(array $environment): void
    {
        \touch($this->directory . '/backups/db-old.dump', \time() - 40 * 86_400);

        $result = $this->backupWith($environment, self::imageRow($this->storeImage('logo bytes'), 'logo bytes'));

        $this->assertNotSame(0, $result['exit']);
        $this->assertSame([$this->artifact('db-*.dump')], $this->offsite(), 'only the expired dump is gone');
        $this->assertStringContainsString('expires after RETENTION_DAYS=14', $result['output']);
        $this->assertSame([], $this->artifacts('images-*.tar'));
        $this->assertSame([], $this->artifacts('.backup-work.*'), 'the lists of identifiers must not stay behind');
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function provideImagesThatCannotBeArchivedDoNotKeepTheDatabaseFromGoingOffsiteCases(): iterable
    {
        yield 'the store cannot be read' => [['FAKE_IMAGE_SCRIPT_FAILS' => 'tar -C']];
        yield 'the volume is not there' => [['FAKE_IMAGE_SCRIPT_FAILS' => 'cd "$STORAGE_LOCAL_PATH"']];
        yield 'the images do not fit' => [['FAKE_FREE_HOST_KIB' => '1026']];
    }

    #[Test]
    public function anOffsiteCopyThatFailedFailsTheRun(): void
    {
        $this->assertNotSame(0, $this->backupWith(['BACKUP_SYNC_CMD' => 'exit 3 # $BACKUP_IMAGES_FILE'])['exit']);
    }

    #[Test]
    public function aHookThatDoesNotNameTheImagesIsCalledOut(): void
    {
        $warning = 'does not name BACKUP_IMAGES_FILE';

        $this->assertStringContainsString($warning, $this->backupWith(['BACKUP_SYNC_CMD' => 'true'])['output']);
        $this->assertStringNotContainsString($warning, $this->backup()['output']);
    }

    #[Test]
    public function bothArtifactsAreReadableByTheirOwnerAlone(): void
    {
        $this->assertSame(0, $this->backup()['exit']);

        foreach ([$this->artifact('db-*.dump'), $this->artifact('images-*.tar')] as $artifact) {
            $this->assertSame(0o600, \fileperms($artifact) & 0o777, $artifact);
        }
    }

    #[Test]
    public function theLostImagesAreNamedOnlyToWhoeverAsks(): void
    {
        $lost = ImageId::generate();
        $this->liveKeys($lost);

        $result = $this->backupWith(['BACKUP_SHOW_LOST' => '1'], self::imageRow($lost, 'lost'));

        $this->assertNotSame(0, $result['exit']);
        $this->assertMatchesRegularExpression('#^lost: ../../' . $lost->toString() . '$#m', $result['output']);
    }

    #[Test]
    public function whatAKilledRestoreLeftOnTheVolumeIsTidied(): void
    {
        $logo = $this->storeImage('logo bytes');
        \rename($this->directory . '/volume/images', $this->directory . '/volume/.images-replaced');
        \mkdir($this->directory . '/volume/images');
        \mkdir($this->directory . '/volume/.images-restoring');
        \file_put_contents($this->directory . '/volume/.images-restoring/copy', 'a second copy of an avatar');
        $this->storeImage('uploaded since');

        $result = $this->backup(self::imageRow($logo, 'logo bytes'));

        $this->assertSame(0, $result['exit'], $result['output']);
        $this->assertSame(['logo bytes', 'uploaded since'], $this->volumeContents());
    }

    #[Test]
    public function aDumpWithNoImageTableIsNotReadAsNothingToArchive(): void
    {
        \file_put_contents($this->directory . '/dump', "PGDMP\n");

        $this->assertNotSame(0, $this->runScript('backup-prod.sh', [], [])['exit']);
        $this->assertSame([], $this->artifacts('images-*.tar'));
    }

    #[Test]
    public function whatAKilledRunLeftBehindIsSwept(): void
    {
        \mkdir($this->directory . '/backups/.backup-work.killed');
        \touch($this->directory . '/backups/.backup-work.killed/expected');

        $this->assertSame(0, $this->backup()['exit']);
        $this->assertSame([], $this->artifacts('.backup-work.*'));
    }

    #[Test]
    public function anExpiredDumpTakesItsImagesWithIt(): void
    {
        $longAgo = \time() - 40 * 86_400;

        \touch($this->directory . '/backups/db-old.dump', $longAgo);
        \touch($this->directory . '/backups/images-old.tar');
        \touch($this->directory . '/backups/images-alone.tar', $longAgo);

        $this->assertSame(0, $this->backup()['exit']);
        $this->assertCount(1, $this->artifacts('db-*.dump'));
        $this->assertCount(1, $this->artifacts('images-*.tar'));
    }

    /**
     * @return array{exit: int, output: string}
     */
    private function backup(string ...$imageRows): array
    {
        return $this->backupWith([], ...$imageRows);
    }

    /**
     * @param array<string, string> $environment
     *
     * @return array{exit: int, output: string}
     */
    private function backupWith(array $environment, string ...$imageRows): array
    {
        \file_put_contents($this->directory . '/dump', self::dumpOf(...$imageRows));

        return $this->runScript('backup-prod.sh', [], $environment + [
            'BACKUP_SYNC_CMD' => \sprintf(
                'printf "%%s\n" "$BACKUP_DB_FILE" "$BACKUP_IMAGES_FILE" > %s',
                \escapeshellarg($this->directory . '/offsite'),
            ),
        ]);
    }

    private function liveKeys(ImageId $id): void
    {
        $value = $id->toString();
        \file_put_contents(
            $this->directory . '/live-keys',
            \sprintf("%s/%s/%s\n", \substr($value, -4, 2), \substr($value, -2), $value),
        );
    }

    /**
     * @return list<string>
     */
    private function offsite(): array
    {
        $file = $this->directory . '/offsite';

        return \is_file($file) ? \explode("\n", \trim((string) \file_get_contents($file))) : [];
    }

    /**
     * @return list<string>
     */
    private function archivedBytes(): array
    {
        $target = $this->directory . '/unpacked';
        \mkdir($target);
        self::shell(['tar', '-C', $target, '-xf', $this->artifact('images-*.tar')]);
        $bytes = \array_map(
            static fn (string $file): string => (string) \file_get_contents($file),
            \glob($target . '/*/*/*') ?: [],
        );
        \sort($bytes);

        return $bytes;
    }

    private function artifact(string $pattern): string
    {
        $artifacts = $this->artifacts($pattern);
        $this->assertCount(1, $artifacts);

        return $artifacts[0];
    }

    /**
     * @return list<string>
     */
    private function artifacts(string $pattern): array
    {
        return \glob($this->directory . '/backups/' . $pattern) ?: [];
    }
}
