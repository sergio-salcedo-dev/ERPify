import { execFile } from "node:child_process";
import { mkdtempSync, readdirSync, readFileSync, rmSync, symlinkSync } from "node:fs";
import { tmpdir } from "node:os";
import path from "node:path";
import { promisify } from "node:util";
import { describe, expect, it } from "vitest";
import { shardRuns } from "../../scripts/e2e-shard.mjs";

/**
 * Holds the shard plan to the suite Playwright itself resolves: whatever the shard count, the shards add up to
 * the whole suite, no test runs twice and no shard is empty. A project added to `playwright.config.ts` that the
 * plan does not name reds here, because the whole suite then holds tests no shard runs.
 */
const PWA_ROOT = path.resolve(__dirname, "../..");
const LISTING_TIMEOUT_MS = 120_000;
const WALL_SPEC = "recovery-readiness-real-api.spec.ts";

interface ListedSuite {
  specs?: { id: string; file: string }[];
  suites?: ListedSuite[];
}

function specsOf(suite: ListedSuite): string[] {
  return [
    ...(suite.specs ?? []).map((spec) => `${spec.file}#${spec.id}`),
    ...(suite.suites ?? []).flatMap(specsOf),
  ];
}

async function listed(args: readonly string[]): Promise<string[]> {
  const { stdout } = await promisify(execFile)(
    process.execPath,
    ["node_modules/@playwright/test/cli.js", "test", "--list", "--reporter=json", ...args],
    { cwd: PWA_ROOT, env: { ...process.env, CI: "1" }, maxBuffer: 32 * 1024 * 1024 },
  );
  return specsOf(JSON.parse(stdout) as ListedSuite);
}

describe("the E2E shard plan", () => {
  it.each([2, 3])(
    "splits the whole suite over %i shards with nothing lost, repeated or empty",
    async (total) => {
      const whole = await listed([]);
      const perShard: string[][] = [];
      for (let current = 1; current <= total; current += 1) {
        const runs = [];
        for (const run of shardRuns(`${current}/${total}`)) runs.push(await listed(run.args));
        perShard.push(runs.flat());
      }

      expect(perShard.map((shard) => shard.length)).not.toContain(0);
      expect(perShard.flat().sort()).toEqual([...whole].sort());
      expect(new Set(whole).size).toBe(whole.length);
    },
    LISTING_TIMEOUT_MS,
  );

  it(
    "gives the recovery wall a run of its own, last, on the last shard only",
    async () => {
      expect(shardRuns("1/2")).toHaveLength(1);

      const [split, wall, ...rest] = shardRuns("2/2");
      expect(rest).toEqual([]);
      expect((await listed(split.args)).filter((spec) => spec.includes(WALL_SPEC))).toEqual([]);

      const wallSpecs = await listed(wall.args);
      expect(wallSpecs).not.toEqual([]);
      expect(wallSpecs.every((spec) => spec.includes(WALL_SPEC))).toBe(true);
    },
    LISTING_TIMEOUT_MS,
  );

  it("writes the wall's reports to places of their own, so they do not replace the shard's", () => {
    const [split, wall] = shardRuns("2/2");

    expect(split.env).toEqual({});
    expect(wall.env).toEqual({
      PLAYWRIGHT_BLOB_OUTPUT_FILE: "blob-report/report-recovery-wall.zip",
      PLAYWRIGHT_HTML_OUTPUT_DIR: "reports/playwright/html-report-recovery-wall",
    });
  });

  it("hands the caller's extra arguments to every run", () => {
    for (const run of shardRuns("2/2", ["--repeat-each=2"])) {
      expect(run.args).toContain("--repeat-each=2");
    }
  });

  it.each(["", "0/2", "3/2", "1", "1.5/2", "1/2/3", " 1/2", "1e0/2", "-1/2", "a/b"])(
    "refuses %j as a shard and repeats what it was given",
    (shard) => {
      expect(() => shardRuns(shard)).toThrow(`Not a shard: "${shard}"`);
    },
  );

  it("runs when it is called through a symlink", async () => {
    const directory = mkdtempSync(path.join(tmpdir(), "e2e-shard-"));
    try {
      const link = path.join(directory, "shard.mjs");
      symlinkSync(path.join(PWA_ROOT, "scripts/e2e-shard.mjs"), link);

      await expect(promisify(execFile)(process.execPath, [link, "9/2"])).rejects.toThrow(
        'Not a shard: "9/2"',
      );
    } finally {
      rmSync(directory, { recursive: true });
    }
  });
});

describe("the E2E specs", () => {
  it("never read which retry they are on, since one that skips a retry reports a failure as a pass", () => {
    const specs = readdirSync(path.join(PWA_ROOT, "tests/e2e"), {
      recursive: true,
      encoding: "utf8",
    }).filter((file) => file.endsWith(".spec.ts"));
    expect(specs.length).toBeGreaterThan(30);

    expect(
      specs.filter((file) =>
        /\.retry\b/.test(readFileSync(path.join(PWA_ROOT, "tests/e2e", file), "utf8")),
      ),
    ).toEqual([]);
  });
});
