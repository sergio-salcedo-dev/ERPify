<?php

declare(strict_types=1);

namespace Erpify\Tests\Support;

use Erpify\Shared\Images\Domain\ImageId;
use Erpify\Tests\Unit\Shared\Images\Infrastructure\LocalImageStorages;
use Override;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Runs `scripts/deploy/backup-prod.sh` and `restore-prod.sh` with a fake `docker` on PATH, shared by the gates that
 * execute them.
 *
 * The fake answers Postgres from variables and records every Compose call, but the scripts' one-off image containers
 * really run: their shell script is executed here, over a temporary directory standing for the image volume. So what
 * these gates read of the image store is what `tar` and `sha256sum` did to real files. A dump is the `PGDMP` magic
 * followed by the plain `COPY` text the real `pg_restore` would print of it.
 *
 * Images are planted through the application's own storage adapter, which is what holds the scripts to its key layout.
 *
 * @internal test support
 */
abstract class ProdBackupScriptTestCase extends TestCase
{
    private const string FAKE_DOCKER = <<<'SH'
        #!/usr/bin/env bash
        # Records `<sub-command> <arguments>` of every `docker compose` call and answers from FAKE_* variables.
        shift
        while [[ "$1" == -* ]]; do
          case "$1" in -p | --env-file | -f) shift 2 ;; *) shift ;; esac
        done
        sub="$1"; shift
        if [[ "$sub" == run && "$*" == *"--entrypoint sh"* ]]; then
          echo "run image-script" >> "$FAKE_CALLS"
          script="${*: -1}"
          cd "$FAKE_CONTAINER_TMP" || exit 99
          STORAGE_LOCAL_PATH="$FAKE_VOLUME" exec sh -euc "${script//\/tmp\//$PWD/}"
        fi
        echo "$sub $*" >> "$FAKE_CALLS"
        case "$sub" in
          ps) echo fake-container ;;
          config) printf '%s\n' "$FAKE_SERVICES" ;;
          exec)
            case "$*" in
              *"pg_restore -U"*) cat > /dev/null; exit "${FAKE_PGRESTORE_EXIT:-0}" ;;
              *"pg_restore -f - "*) cat ;;
              *pg_dump*) cat "$FAKE_DUMP" ;;
              *"SELECT "*) cat "$FAKE_LIVE_KEYS" ;;
              *"psql "*"-f -"*) cat > "$FAKE_SQL" ;;
              *"DELETE FROM image"*) exit "${FAKE_DROP_PREVIEWS_EXIT:-0}" ;;
              *) cat > /dev/null ;;
            esac
            ;;
          run)
            if [[ "$*" == *replay-ledger* ]]; then exit "${FAKE_REPLAY_EXIT:-0}"; fi
            if [[ "$*" == *set-override* ]]; then
              echo 00000000-0000-4000-8000-000000000000
              exit "${FAKE_OVERRIDE_EXIT:-0}"
            fi
            ;;
        esac
        exit 0
        SH;

    protected string $directory = '';

    #[Override]
    protected function setUp(): void
    {
        $this->directory = \sys_get_temp_dir() . '/prod-backup-' . \bin2hex(\random_bytes(6));
        \mkdir($this->directory . '/bin', 0o777, true);
        \mkdir($this->directory . '/backups');
        \mkdir($this->directory . '/container-tmp');
        \mkdir($this->directory . '/volume/images', 0o777, true);
        \file_put_contents($this->directory . '/env', "SERVER_NAME=erpify.local\n");
        \file_put_contents($this->directory . '/live-keys', '');
        \file_put_contents($this->directory . '/bin/docker', self::FAKE_DOCKER);
        \chmod($this->directory . '/bin/docker', 0o755);
    }

    #[Override]
    protected function tearDown(): void
    {
        self::shell(['rm', '-rf', $this->directory]);
    }

    /**
     * @param list<string>          $arguments
     * @param array<string, string> $environment
     *
     * @return array{exit: int, output: string}
     */
    protected function runScript(string $script, array $arguments, array $environment): array
    {
        $root = RepositoryRoot::path();
        $this->assertNotNull($root, 'The repository root is unreachable (/app/repo bind mount).');

        $process = new Process(
            ['bash', $root . '/scripts/deploy/' . $script, ...$arguments],
            null,
            $environment + [
                'PATH' => $this->directory . '/bin:' . (\getenv('PATH') ?: '/usr/bin:/bin'),
                'PROD_ENV_FILE' => $this->directory . '/env',
                'BACKUP_DIR' => $this->directory . '/backups',
                'BACKUP_MIN_FREE_MB' => '1',
                'COMPOSE_PROJECT_NAME' => 'backup-test',
                'RESTORE_YES' => '1',
                'FAKE_CALLS' => $this->directory . '/calls',
                'FAKE_DUMP' => $this->directory . '/dump',
                'FAKE_LIVE_KEYS' => $this->directory . '/live-keys',
                'FAKE_CONTAINER_TMP' => $this->directory . '/container-tmp',
                'FAKE_SQL' => $this->directory . '/sql',
                'FAKE_VOLUME' => $this->directory . '/volume',
                'FAKE_SERVICES' => "php\nmessenger_worker\nscheduler_worker\ndatabase",
            ],
            null,
            60,
        );
        $process->run();

        return [
            'exit' => (int) $process->getExitCode(),
            'output' => $process->getOutput() . $process->getErrorOutput(),
        ];
    }

    /**
     * Stores bytes the way the application does.
     */
    protected function storeImage(string $bytes): ImageId
    {
        $id = ImageId::generate();
        LocalImageStorages::rootedAt($this->directory . '/volume/images')->store($id, $bytes);

        return $id;
    }

    /**
     * One row of the `image` table as `COPY` prints it, for the bytes the row was written with.
     */
    protected static function imageRow(ImageId $id, string $bytes, ?string $documentId = null): string
    {
        return \implode("\t", [
            $id->toString(),
            '2026-12-01 10:00:00+00',
            \hash('sha256', $bytes),
            null === $documentId ? '\N' : 'Documents.Document',
            $documentId ?? '\N',
        ]);
    }

    protected static function dumpOf(string ...$imageRows): string
    {
        return "PGDMP\nCOPY public.image (id, created_at, digest, origin_type, origin_id) FROM stdin;\n"
            . \implode('', \array_map(static fn (string $row): string => $row . "\n", $imageRows))
            . "\\.\n";
    }

    /**
     * Every file on the volume, whatever directory it lies in, by the bytes it holds.
     *
     * @return list<string> sorted
     */
    protected function volumeContents(): array
    {
        $found = self::shell(['find', $this->directory . '/volume', '-type', 'f']);
        $contents = \array_map(
            static fn (string $file): string => (string) \file_get_contents($file),
            \array_filter(\explode("\n", $found)),
        );
        \sort($contents);

        return $contents;
    }

    /**
     * @param list<string> $command
     */
    protected static function shell(array $command): string
    {
        $process = new Process($command);
        $process->mustRun();

        return $process->getOutput();
    }

    protected function storedPath(ImageId $id): string
    {
        $found = self::shell(['find', $this->directory . '/volume/images', '-name', $id->toString()]);
        $path = \trim($found);
        $this->assertNotSame('', $path, 'the image is not in the store');

        return $path;
    }

    /**
     * @return list<string> one entry per Compose call: the sub-command and its arguments
     */
    protected function calls(): array
    {
        $file = $this->directory . '/calls';

        return \is_file($file) ? \array_values(\array_filter(\explode("\n", (string) \file_get_contents($file)))) : [];
    }

    /**
     * @return list<string> the sub-command of each call
     */
    protected function subcommands(): array
    {
        return \array_map(static fn (string $call): string => \explode(' ', $call)[0], $this->calls());
    }
}
