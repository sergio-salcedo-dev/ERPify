import { spawnSync } from "node:child_process";
import { chmodSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from "node:fs";
import { tmpdir } from "node:os";
import path from "node:path";
import { afterEach, beforeEach, describe, expect, it } from "vitest";
import { parseUsage, verdict, WARNING_SHARE } from "../../scripts/e2e-memory-report.mjs";

const SCRIPT = path.resolve(__dirname, "../../scripts/e2e-memory-report.mjs");
const MEBIBYTE = 1024 * 1024;
const CAP = 4096 * MEBIBYTE;
const RUNNING = { OOMKilled: false, Running: true, ExitCode: 0 };

function usageAt(share: number) {
  return { peak: share * CAP, anon: 1024 * MEBIBYTE, file: 512 * MEBIBYTE };
}

describe("the verdict on the PWA container's memory", () => {
  it("names the memory kill, even when the kernel left the container running", () => {
    const stopped = verdict({ OOMKilled: true, Running: false, ExitCode: 137 }, CAP, null);
    const survived = verdict({ ...RUNNING, OOMKilled: true }, CAP, usageAt(1));

    for (const { level, message } of [stopped, survived]) {
      expect(level).toBe("error");
      expect(message).toContain("OUT OF MEMORY");
      expect(message).toContain("4096 MiB");
    }
  });

  it("does not blame memory for a container that stopped for another reason", () => {
    const { level, message } = verdict(
      { OOMKilled: false, Running: false, ExitCode: 7 },
      CAP,
      null,
    );

    expect(level).toBe("error");
    expect(message).toContain("exit code 7");
    expect(message).not.toContain("OUT OF MEMORY");
  });

  it("states the peak, its share of the cap and what it is made of on a comfortable run", () => {
    const { level, message } = verdict(RUNNING, CAP, usageAt(0.5));

    expect(level).toBe("notice");
    expect(message).toContain("2048 MiB of 4096 MiB (50%)");
    expect(message).toContain("1024 MiB anonymous, 512 MiB page cache");
  });

  it("warns above the warning share and not at it", () => {
    expect(verdict(RUNNING, CAP, usageAt(WARNING_SHARE)).level).toBe("notice");
    expect(verdict(RUNNING, CAP, usageAt(WARNING_SHARE + 0.01)).level).toBe("warning");
  });

  it("refuses a container without a cap, whose peak has nothing to be compared with", () => {
    expect(verdict(RUNNING, 0, usageAt(0.5))).toMatchObject({
      level: "error",
      message: expect.stringContaining("no memory cap"),
    });
  });
});

describe("the cgroup figures", () => {
  it("reads the whole-word fields of memory.stat", () => {
    expect(parseUsage("300\n", "anon 200\nfile 100\nanon_thp 7\nfile_mapped 9\n")).toEqual({
      peak: 300,
      anon: 200,
      file: 100,
    });
  });

  it.each([
    ["", "anon 1\nfile 1"],
    ["1", "file 1"],
    ["1", "anon 1"],
  ])("refuses figures it cannot read (%j, %j)", (peak, stat) => {
    expect(() => parseUsage(peak, stat)).toThrow("Unreadable cgroup figures");
  });
});

describe("the report as the job runs it", () => {
  let directory: string;

  beforeEach(() => {
    directory = mkdtempSync(path.join(tmpdir(), "e2e-memory-"));
  });

  afterEach(() => rmSync(directory, { recursive: true }));

  function report(container: string, state: object) {
    const summary = path.join(directory, "summary.md");
    writeFileSync(summary, "");
    const docker = path.join(directory, "docker");
    const inspected = JSON.stringify([{ State: state, HostConfig: { Memory: CAP } }]);
    writeFileSync(
      docker,
      `#!/bin/sh
case "$*" in
  "compose ps --all --quiet pwa") echo '${container}' ;;
  "inspect ${container}") echo '${inspected}' ;;
  *memory.peak) echo ${1024 * MEBIBYTE} ;;
  *memory.stat) printf 'anon ${512 * MEBIBYTE}\\nfile ${256 * MEBIBYTE}\\n' ;;
  *) echo "unexpected: $*" >&2; exit 64 ;;
esac
`,
    );
    chmodSync(docker, 0o755);
    const { status, stdout } = spawnSync(process.execPath, [SCRIPT], {
      encoding: "utf8",
      env: {
        ...process.env,
        PATH: `${directory}:${process.env.PATH}`,
        GITHUB_ACTIONS: "true",
        GITHUB_STEP_SUMMARY: summary,
      },
    });
    return { status, stdout, summary: readFileSync(summary, "utf8") };
  }

  it("annotates a green run with its peak and passes", () => {
    const { status, stdout, summary } = report("c0ffee", RUNNING);

    expect(status).toBe(0);
    expect(stdout).toMatch(/^::notice title=PWA container memory::.*1024 MiB of 4096 MiB \(25%\)/);
    expect(summary).toContain("1024 MiB of 4096 MiB (25%)");
  });

  it("fails with an annotation naming the kill, without reading a cgroup that is gone", () => {
    const { status, stdout, summary } = report("c0ffee", {
      OOMKilled: true,
      Running: false,
      ExitCode: 137,
    });

    expect(status).toBe(1);
    expect(stdout).toMatch(/^::error title=PWA container memory::OUT OF MEMORY/);
    expect(summary).toContain("OUT OF MEMORY");
  });

  it("fails when the project has no such container", () => {
    expect(report("", RUNNING).status).toBe(1);
  });
});
