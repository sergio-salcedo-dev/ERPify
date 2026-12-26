#!/usr/bin/env node
/**
 * Reports how close the `pwa` container of an E2E stack came to its memory cap.
 *
 *     COMPOSE_PROJECT_NAME=<project> node scripts/e2e-memory-report.mjs
 *
 * Run it after the suite, whatever the suite's outcome. A container killed at its cap is named as such and exits 1,
 * because the suite can only report it as every later page missing its elements. A peak above
 * {@link WARNING_SHARE} of the cap is a warning on a green run. Under GitHub Actions both are annotations, and the
 * figure also goes to the job summary.
 *
 * The figures are the kernel's own, read from the container's cgroup (v2). `memory.peak` counts page cache as well
 * as anonymous memory; the two are printed apart because only the anonymous part cannot be reclaimed.
 */
import { execFileSync } from "node:child_process";
import { appendFileSync } from "node:fs";
import path from "node:path";
import { fileURLToPath } from "node:url";

const REPOSITORY_ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), "../..");
const SERVICE = "pwa";
const CGROUP = "/sys/fs/cgroup";
const MEBIBYTE = 1024 * 1024;

/** The share of the cap above which a run that passed is worth a warning. */
export const WARNING_SHARE = 0.8;

/**
 * @typedef {{ OOMKilled: boolean, Running: boolean, ExitCode: number }} ContainerState
 * @typedef {{ peak: number, anon: number, file: number }} MemoryUsage bytes
 * @typedef {{ level: "error" | "warning" | "notice", message: string }} Verdict
 */

/** @param {number} bytes */
const mebibytes = (bytes) => `${Math.round(bytes / MEBIBYTE)} MiB`;

/**
 * @param {ContainerState} state
 * @param {number} cap bytes, 0 when the container has none
 * @param {MemoryUsage | null} usage null once the container has stopped, which removes its cgroup
 * @returns {Verdict}
 */
export function verdict(state, cap, usage) {
  if (state.OOMKilled) {
    return {
      level: "error",
      message:
        `OUT OF MEMORY: the kernel killed a process of the ${SERVICE} container at its ${mebibytes(cap)} cap. ` +
        "Test failures after that moment are its consequence, not defects of their own.",
    };
  }
  if (!state.Running || usage === null) {
    return {
      level: "error",
      message: `The ${SERVICE} container stopped during the run (exit code ${state.ExitCode}), not killed for memory.`,
    };
  }
  const composition = `now ${mebibytes(usage.anon)} anonymous, ${mebibytes(usage.file)} page cache`;
  if (cap === 0) {
    return {
      level: "error",
      message: `The ${SERVICE} container has no memory cap. Peak ${mebibytes(usage.peak)}; ${composition}.`,
    };
  }
  const share = usage.peak / cap;
  const figures = `${mebibytes(usage.peak)} of ${mebibytes(cap)} (${Math.round(share * 100)}%); ${composition}.`;
  return share > WARNING_SHARE
    ? {
        level: "warning",
        message: `The ${SERVICE} container is close to its memory cap: peak ${figures}`,
      }
    : { level: "notice", message: `The ${SERVICE} container's memory peak: ${figures}` };
}

/**
 * @param {string} peak the text of `memory.peak`
 * @param {string} stat the text of `memory.stat`
 * @returns {MemoryUsage}
 */
export function parseUsage(peak, stat) {
  const fields = new Map(
    stat.split("\n").map((line) => /** @type {[string, string]} */ (line.split(" "))),
  );
  const usage = {
    peak: Number.parseInt(peak, 10),
    anon: Number.parseInt(fields.get("anon") ?? "", 10),
    file: Number.parseInt(fields.get("file") ?? "", 10),
  };
  if (Object.values(usage).some(Number.isNaN)) {
    throw new Error(`Unreadable cgroup figures: ${JSON.stringify(usage)}`);
  }
  return usage;
}

/** @param {string[]} args */
const docker = (args) =>
  execFileSync("docker", args, { cwd: REPOSITORY_ROOT, encoding: "utf8" }).trim();

/** @param {string} container @param {string} file */
const cgroupFile = (container, file) => docker(["exec", container, "cat", `${CGROUP}/${file}`]);

function main() {
  const container = docker(["compose", "ps", "--all", "--quiet", SERVICE]);
  if (container === "") throw new Error(`No ${SERVICE} container in this Compose project.`);

  const [{ State: state, HostConfig: hostConfig }] = JSON.parse(docker(["inspect", container]));
  const usage = state.Running
    ? parseUsage(cgroupFile(container, "memory.peak"), cgroupFile(container, "memory.stat"))
    : null;

  const { level, message } = verdict(state, hostConfig.Memory, usage);
  console.log(
    process.env.GITHUB_ACTIONS ? `::${level} title=PWA container memory::${message}` : message,
  );
  if (process.env.GITHUB_STEP_SUMMARY)
    appendFileSync(process.env.GITHUB_STEP_SUMMARY, `${message}\n`);

  return level === "error" ? 1 : 0;
}

if (import.meta.main) {
  process.exitCode = main();
}
