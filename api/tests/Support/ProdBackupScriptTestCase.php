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
    /** The second of two people, or of two organizations. */
    protected const string OTHER = '019b0000-0000-7000-8000-0000000000a2';

    private const string FAKE_DOCKER = <<<'SH'
        #!/usr/bin/env bash
        # Records `<sub-command> <arguments>` of every `docker compose` call and answers from FAKE_* variables.
        #
        # The script itself, whatever subshell of it called: the outermost process of its name.
        script_pid() {
          local pid="$PPID" up
          while up="$(awk '{ print $4 }' "/proc/$pid/stat")" && grep -qa scripts/deploy/ "/proc/$up/cmdline"; do
            pid="$up"
          done
          echo "$pid"
        }
        if [[ -n "${FAKE_READER_LOST_AT:-}" && "$*" == *"$FAKE_READER_LOST_AT"* ]]; then
          kill "$(cat "$FAKE_READER")" 2> /dev/null
          while kill -0 "$(cat "$FAKE_READER")" 2> /dev/null; do sleep 0.05; done
        fi
        if [[ "$1" == inspect ]]; then cat "$FAKE_STARTED"; exit 0; fi
        shift
        while [[ "$1" == -* ]]; do
          case "$1" in -p | --env-file | -f) shift 2 ;; *) shift ;; esac
        done
        sub="$1"; shift
        if [[ "$sub" == run && "$*" == *"--entrypoint sh"* ]]; then
          while [[ "$1" != -euc ]]; do shift; done
          script="$2"; shift 2
          echo "run image-script" >> "$FAKE_CALLS"
          [[ -z "${FAKE_IMAGE_SCRIPT_FAILS:-}" || "$script" != *"$FAKE_IMAGE_SCRIPT_FAILS"* ]] || exit 1
          cd "$FAKE_CONTAINER_TMP" || exit 99
          export STORAGE_LOCAL_PATH="$FAKE_VOLUME"
          if [[ -n "${FAKE_STAGED_BYTES:-}" && "$script" == *"-C .images-restoring -xf"* ]]; then
            exec sh -euc "${script//\/tmp\//$PWD/}" "$@" < <(sed "$FAKE_STAGED_BYTES")
          fi
          if [[ -n "${FAKE_IMAGE_STDIN_LOST:-}" && "$script" == *"$FAKE_IMAGE_STDIN_LOST"* ]]; then
            exec < /dev/null
          fi
          exec sh -euc "${script//\/tmp\//$PWD/}" "$@"
        fi
        args="$*"
        echo "$sub ${args//$'\n'/ }" >> "$FAKE_CALLS"
        case "$sub" in
          ps)
            if [[ "$*" == *database && -n "${FAKE_DATABASE_DOWN:-}" ]]; then :
            elif [[ "$*" != *--format* ]]; then echo fake-container
            elif [[ "$1" == -a ]]; then [[ ! -e "$FAKE_STARTED" ]] || echo "False fake-container"
            elif [[ -e "$FAKE_STOPPED" ]]; then echo True
            else echo False; fi
            ;;
          stop) script_pid > "$FAKE_STOPPED" ;;
          start | up)
            [[ -z "${FAKE_START_EXIT:-}" ]] || exit "$FAKE_START_EXIT"
            rm -f "$FAKE_STOPPED"
            echo "fake-container $(date +%s%N)" > "$FAKE_STARTED"
            ;;
          config) printf '%s\n' "$FAKE_SERVICES" ;;
          exec)
            case "$*" in
              *"DROP SCHEMA"*)
                FAKE_SCRIPT_PID="$(script_pid)" bash -c "${*: -1}" || exit $?
                cp "$FAKE_ACCESS/of-the-dump" "$FAKE_ACCESS/live"
                ;;
              *"pg_restore -f - "*) cat ;;
              *pg_dump*) cat "$FAKE_DUMP" ;;
              *"psql "*)
                statement="${*: -1}"
                [[ "$statement" != *"-f -"* ]] || statement="$(cat)"
                if [[ "$statement" == *"max(recorded_on)"* && "$statement" != *identity_user* ]]; then
                  grep '^latest' "$FAKE_ACCESS/live"
                  exit $?
                fi
                if [[ "$statement" == *identity_user* ]]; then
                  if [[ -n "${FAKE_COMPARISON_SIGNAL:-}" && -e "$FAKE_RESTORED" ]]; then
                    kill -s "$FAKE_COMPARISON_SIGNAL" "$(cat "$FAKE_STOPPED")"
                  fi
                  cat "$FAKE_ACCESS/live"
                  [[ "$(tail -n 1 "$FAKE_ACCESS/live")" == end ]] || exit "${FAKE_ACCESS_EXIT:-0}"
                  exit 0
                fi
                printf '%s\n' "$statement" >> "$FAKE_SQL"
                case "$statement" in
                  *"SELECT "*) cat "$FAKE_LIVE_KEYS" ;;
                  *"origin_id IS NOT NULL"*) exit "${FAKE_DROP_PREVIEWS_EXIT:-0}" ;;
                esac
                ;;
              *) cat > /dev/null ;;
            esac
            ;;
          run)
            if [[ "$*" == *database:roles:assert* ]]; then exit "${FAKE_ROLES_EXIT:-0}"; fi
            if [[ "$*" == *replay-ledger* ]]; then
              exit "${FAKE_REPLAY_EXIT:-0}"
            fi
            if [[ "$*" == *set-override* ]]; then
              echo 00000000-0000-4000-8000-000000000000
              exit "${FAKE_OVERRIDE_EXIT:-0}"
            fi
            ;;
        esac
        exit 0
        SH;

    /** The database container's own pg_restore. Asked to, it interrupts the script that is waiting for it. */
    private const string FAKE_PG_RESTORE = <<<'SH'
        #!/usr/bin/env bash
        cat > /dev/null
        echo "-- the dump"
        [[ -z "${FAKE_PGRESTORE_SIGNAL:-}" ]] || kill -s "$FAKE_PGRESTORE_SIGNAL" "$FAKE_SCRIPT_PID"
        exit "${FAKE_PGRESTORE_EXIT:-0}"
        SH;

    /** The psql that pg_restore feeds: it keeps what it was sent, and like the real one ends well at the end of it. */
    private const string FAKE_PSQL = <<<'SH'
        #!/usr/bin/env bash
        cat > "$FAKE_RESTORED"
        exit "${FAKE_PSQL_EXIT:-0}"
        SH;

    /** Free space is the real one unless a case names it: the volume is asked as `.`, the host by its path. */
    private const string FAKE_DF = <<<'SH'
        #!/usr/bin/env bash
        free="${FAKE_FREE_HOST_KIB:-}"
        [[ "${*: -1}" != . ]] || free="${FAKE_FREE_VOLUME_KIB:-}"
        [[ -n "$free" ]] || exec /usr/bin/env -S PATH=/usr/bin:/bin df "$@"
        printf 'Filesystem 1024-blocks Used Available Capacity Mounted\nfake 1 1 %s 1%% /\n' "$free"
        SH;

    /** What both databases answer unless a case says otherwise: one organization, and nobody came back to it. */
    private const string NOTHING_HAPPENED = "latest\t2026-12-01\n"
        . "organization\t019b0000-0000-7000-8000-0000000000f1\t-\tFirst\nend\n";

    protected string $directory = '';

    #[Override]
    protected function setUp(): void
    {
        $this->directory = \sys_get_temp_dir() . '/prod-backup-' . \bin2hex(\random_bytes(6));
        \mkdir($this->directory . '/bin', 0o777, true);
        \mkdir($this->directory . '/backups');
        \mkdir($this->directory . '/container-tmp');
        \mkdir($this->directory . '/access');
        \file_put_contents($this->directory . '/started', "fake-container 1\n");
        \file_put_contents($this->directory . '/access/live', self::NOTHING_HAPPENED);
        \file_put_contents($this->directory . '/access/of-the-dump', self::NOTHING_HAPPENED);
        \mkdir($this->directory . '/volume/images', 0o777, true);
        \file_put_contents($this->directory . '/env', "SERVER_NAME=erpify.local\n");
        \file_put_contents($this->directory . '/live-keys', '');
        \file_put_contents($this->directory . '/sql', '');

        $commands = [
            'docker' => self::FAKE_DOCKER,
            'pg_restore' => self::FAKE_PG_RESTORE,
            'psql' => self::FAKE_PSQL,
            'df' => self::FAKE_DF,
        ];

        foreach ($commands as $name => $body) {
            \file_put_contents($this->directory . '/bin/' . $name, $body);
            \chmod($this->directory . '/bin/' . $name, 0o755);
        }
    }

    #[Override]
    protected function tearDown(): void
    {
        self::shell(['rm', '-rf', $this->directory]);
    }

    /**
     * @param list<string>          $arguments
     * @param array<string, string> $environment
     * @param string|null           $through     what runs the script instead of bash alone, with its path as `$1`
     *
     * @return array{exit: int, output: string}
     */
    protected function runScript(string $script, array $arguments, array $environment, ?string $through = null): array
    {
        $root = RepositoryRoot::path();
        $this->assertNotNull($root, 'The repository root is unreachable (/app/repo bind mount).');

        $process = new Process(
            [
                'bash',
                ...(null === $through ? [] : ['-c', $through, 'bash']),
                $root . '/scripts/deploy/' . $script,
                ...$arguments,
            ],
            null,
            $environment + [
                'PATH' => $this->directory . '/bin:' . (\getenv('PATH') ?: '/usr/bin:/bin'),
                'PROD_ENV_FILE' => $this->directory . '/env',
                'BACKUP_DIR' => $this->directory . '/backups',
                'BACKUP_MIN_FREE_MB' => '1',
                'COMPOSE_PROJECT_NAME' => 'backup-test',
                'RESTORE_YES' => '1',
                'FAKE_ACCESS' => $this->directory . '/access',
                'FAKE_CALLS' => $this->directory . '/calls',
                'FAKE_DUMP' => $this->directory . '/dump',
                'FAKE_LIVE_KEYS' => $this->directory . '/live-keys',
                'FAKE_CONTAINER_TMP' => $this->directory . '/container-tmp',
                'FAKE_STARTED' => $this->directory . '/started',
                'FAKE_STOPPED' => $this->directory . '/stopped',
                'FAKE_READER' => $this->directory . '/reader',
                'FAKE_RESTORED' => $this->directory . '/restored',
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

    /** It prints, as the real one does, and like it fails when that cannot be written. */
    protected function plantAMake(): void
    {
        $make = $this->directory . '/bin/make';
        \file_put_contents($make, <<<'SH'
            #!/usr/bin/env bash
            echo "$*" >> "$FAKE_CALLS"
            if [[ "$*" == *"$FAKE_READER_LOST_AT"* ]]; then
              kill "$(cat "$FAKE_READER")" 2> /dev/null
              while kill -0 "$(cat "$FAKE_READER")" 2> /dev/null; do sleep 0.05; done
            fi
            [[ "$*" != *"$FAKE_MAKE_FAILS_AT"* ]] || exit 2
            echo done || exit 1
            SH);
        \chmod($make, 0o755);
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
            (string) \strlen($bytes),
            null === $documentId ? '\N' : 'Documents.Document',
            $documentId ?? '\N',
        ]);
    }

    protected static function dumpOf(string ...$imageRows): string
    {
        return "PGDMP\nCOPY public.image (id, created_at, digest, byte_size, origin_type, origin_id) FROM stdin;\n"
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

    /**
     * What the scripts asked of `psql`, statement after statement, exactly as sent.
     */
    protected function sql(): string
    {
        return (string) \file_get_contents($this->directory . '/sql');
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
