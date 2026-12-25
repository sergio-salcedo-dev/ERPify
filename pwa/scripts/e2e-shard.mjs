#!/usr/bin/env node
/**
 * Runs one shard of the E2E suite.
 *
 *     node scripts/e2e-shard.mjs <current>/<total> [playwright options]
 *
 * Playwright shards only the projects nothing depends on and runs a dependency whole wherever its dependent
 * lands. `recovery-wall` depends on `chromium`, so a plain `--shard` sees a single test to divide: the shard
 * holding it runs the entire suite and every other one runs nothing. The two projects are therefore separate
 * runs here. `chromium` alone is split, and the last shard then runs `recovery-wall` by itself, which keeps the
 * order the dependency states on the one stack that needs it.
 *
 * The runs stop at the first that fails, as a dependency would, and that run's exit code is this one's.
 *
 * The extra arguments go to every run. Pass only options that keep every test, such as `--repeat-each`: a path,
 * `--grep` or `--last-failed` leaves one of the runs with nothing and fails it. To filter, run the suite unsharded.
 */
import { spawnSync } from "node:child_process";
import path from "node:path";
import { fileURLToPath } from "node:url";

const PWA_ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), "..");
const PLAYWRIGHT_CLI = path.join(PWA_ROOT, "node_modules/@playwright/test/cli.js");

const WALL_PROJECT = "recovery-wall";

/**
 * The Playwright runs one shard is made of, in order.
 *
 * @param {string} shard `<current>/<total>`
 * @param {readonly string[]} [extraArgs]
 * @returns {{ project: string, args: string[], env: Record<string, string> }[]}
 */
export function shardRuns(shard, extraArgs = []) {
  const [, current, total] = (/^(\d+)\/(\d+)$/.exec(shard) ?? []).map(Number);
  if (!(current >= 1 && current <= total)) {
    throw new Error(`Not a shard: "${shard}". Expected <current>/<total>, such as 1/2.`);
  }

  const split = {
    project: "chromium",
    args: ["--project=chromium", `--shard=${current}/${total}`, ...extraArgs],
    env: {},
  };
  if (current < total) return [split];

  // Each reporter clears what the run before it wrote, so the wall's reports get places of their own.
  const wall = {
    project: WALL_PROJECT,
    args: [`--project=${WALL_PROJECT}`, "--no-deps", ...extraArgs],
    env: {
      PLAYWRIGHT_BLOB_OUTPUT_FILE: "blob-report/report-recovery-wall.zip",
      PLAYWRIGHT_HTML_OUTPUT_DIR: "reports/playwright/html-report-recovery-wall",
    },
  };

  return [split, wall];
}

function main([shard = "", ...extraArgs]) {
  const runs = shardRuns(shard, extraArgs);

  for (const [index, { project, args, env }] of runs.entries()) {
    const { status } = spawnSync(process.execPath, [PLAYWRIGHT_CLI, "test", ...args], {
      cwd: PWA_ROOT,
      env: { ...process.env, ...env },
      stdio: "inherit",
    });
    if (status === 0) continue;

    for (const skipped of runs.slice(index + 1)) {
      console.error(`${skipped.project} not run: ${project} failed.`);
    }
    return status ?? 1;
  }

  return 0;
}

if (import.meta.main) {
  process.exitCode = main(process.argv.slice(2));
}
