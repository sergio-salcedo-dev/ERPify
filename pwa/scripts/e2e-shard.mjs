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
 * The runs stop at the first that fails, as a dependency would, and that run's exit code is this one's. The
 * extra arguments go to every run, so they are options and not a spec path.
 */
import { spawnSync } from "node:child_process";
import path from "node:path";
import { fileURLToPath } from "node:url";

const PWA_ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), "..");
const PLAYWRIGHT_CLI = path.join(PWA_ROOT, "node_modules/@playwright/test/cli.js");

/**
 * The Playwright runs shard `current` of `total` is made of, in order.
 *
 * @param {number} current
 * @param {number} total
 * @param {readonly string[]} [extraArgs]
 * @returns {{ args: string[], env: Record<string, string> }[]}
 */
export function shardRuns(current, total, extraArgs = []) {
  if (!Number.isInteger(current) || !Number.isInteger(total) || current < 1 || current > total) {
    throw new Error(`Not a shard: "${current}/${total}". Expected <current>/<total>, such as 1/2.`);
  }

  const split = {
    args: ["--project=chromium", `--shard=${current}/${total}`, ...extraArgs],
    env: {},
  };
  if (current < total) return [split];

  // A blob report clears its directory unless it is given a file of its own, which would discard the shard's.
  const wall = {
    args: ["--project=recovery-wall", "--no-deps", ...extraArgs],
    env: { PLAYWRIGHT_BLOB_OUTPUT_FILE: "blob-report/report-recovery-wall.zip" },
  };

  return [split, wall];
}

function main([shard = "", ...extraArgs]) {
  const [current, total] = shard.split("/").map(Number);

  for (const { args, env } of shardRuns(current, total, extraArgs)) {
    const { status } = spawnSync(process.execPath, [PLAYWRIGHT_CLI, "test", ...args], {
      cwd: PWA_ROOT,
      env: { ...process.env, ...env },
      stdio: "inherit",
    });
    if (status !== 0) return status ?? 1;
  }

  return 0;
}

if (process.argv[1] && path.resolve(process.argv[1]) === fileURLToPath(import.meta.url)) {
  process.exitCode = main(process.argv.slice(2));
}
