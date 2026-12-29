<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Gate;

use Erpify\Tests\Support\Dig;
use Erpify\Tests\Support\RepositoryRoot;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Every volume the production stack declares is archived by `backup-prod.sh` and put back by `restore-prod.sh`, or
 * carries the reason why it is not. A volume added with neither is state that a restore silently leaves empty.
 *
 * What a green does not prove: that a reason is a good one, that the commands named here work (the script gates beside
 * this one and the drill do that), or anything of the offsite copy. A mount with no name is refused, since nothing
 * could list it here; bind mounts are the host's own files and are not read.
 *
 * @internal
 */
#[CoversNothing]
final class ProdVolumeBackupGateTest extends TestCase
{
    /** The stack production runs; the rehearsal overlay adds a mail catcher and no volume. */
    private const array STACK = ['compose.yaml', 'compose.prod.yaml'];

    /** Volume => the command that takes it into the backup, and the one that brings it back. */
    private const array BACKED_UP = [
        'database_data' => ['pg_dump -U', 'sh -c "$DATABASE_RESTORE"'],
        'image_storage' => ['images_archive "', 'images_install_staged'],
    ];

    private const array NOT_BACKED_UP = [
        'document_storage' => 'open: no evidence backup is provisioned, and ingest stays closed in production until a '
            . 'restore of one is proven (DocumentsIngestProofGateTest)',
        'caddy_data' => 'ACME account and certificates, issued again on the next boot',
        'caddy_config' => 'the autosave of a configuration the image carries',
        'caddy_access_log' => 'a restore would bring back lines the 14-day retention had deleted',
        'clamav_db' => 'public signatures, downloaded again on a cold start',
    ];

    #[Test]
    public function everyProductionVolumeIsBackedUpOrSaysWhyNot(): void
    {
        $declared = [];

        foreach (self::STACK as $file) {
            $declared += Dig::array(['volumes' => [], ...$this->compose($file)], 'volumes');
        }

        $declared = \array_keys($declared);
        $answered = [...\array_keys(self::BACKED_UP), ...\array_keys(self::NOT_BACKED_UP)];
        \sort($declared);
        \sort($answered);

        $this->assertSame(
            $answered,
            $declared,
            'A production volume has neither a backup nor a declared reason, or an entry here names no volume.',
        );
    }

    #[Test]
    public function theScriptsStillRunTheCommandsThatBackEachVolumeUpAndBringItBack(): void
    {
        $backup = $this->commandsOf('backup-prod.sh');
        $restore = $this->commandsOf('restore-prod.sh');

        foreach (self::BACKED_UP as $volume => [$archive, $install]) {
            $this->assertStringContainsString($archive, $backup, $volume . ' is no longer archived');
            $this->assertStringContainsString($install, $restore, $volume . ' is no longer restored');
        }
    }

    #[Test]
    public function noProductionServiceMountsAVolumeWithoutAName(): void
    {
        $mounts = 0;

        foreach (self::STACK as $file) {
            foreach (Dig::array($this->compose($file), 'services') as $service => $definition) {
                foreach ((array) (\is_array($definition) ? $definition['volumes'] ?? [] : []) as $mount) {
                    ++$mounts;
                    $this->assertFalse(
                        self::isAnonymous($mount),
                        \sprintf('%s of %s mounts an unnamed volume: %s', $service, $file, \json_encode($mount)),
                    );
                }
            }
        }

        $this->assertGreaterThan(0, $mounts);
        $this->assertTrue(self::isAnonymous('/data'));
        $this->assertTrue(self::isAnonymous(['type' => 'volume', 'target' => '/data']));
    }

    private static function isAnonymous(mixed $mount): bool
    {
        return \is_string($mount)
            ? !\str_contains($mount, ':')
            : \is_array($mount) && 'volume' === ($mount['type'] ?? null) && !isset($mount['source']);
    }

    /**
     * @return array<array-key, mixed>
     */
    private function compose(string $file): array
    {
        $parsed = Yaml::parseFile($this->root() . '/' . $file);
        $this->assertIsArray($parsed);

        return $parsed;
    }

    /**
     * A script without its comment lines, so a command that is only described does not count as run.
     */
    private function commandsOf(string $script): string
    {
        $source = (string) \file_get_contents($this->root() . '/scripts/deploy/' . $script);

        return (string) \preg_replace('/^\s*#.*$/m', '', $source);
    }

    private function root(): string
    {
        return RepositoryRoot::path() ?? $this->fail('The repository root is unreachable (/app/repo bind mount).');
    }
}
