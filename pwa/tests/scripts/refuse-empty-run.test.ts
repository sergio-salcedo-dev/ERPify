import type { Suite } from "@playwright/test/reporter";
import { afterEach, describe, expect, it, vi } from "vitest";
import RefuseEmptyRun from "../e2e/reporters/refuseEmptyRun";

function suiteOf(count: number): Suite {
  return { allTests: () => Array.from({ length: count }) } as unknown as Suite;
}

describe("RefuseEmptyRun", () => {
  afterEach(() => vi.restoreAllMocks());

  it("fails a run that selected no test and says so", async () => {
    const stderr = vi.spyOn(console, "error").mockImplementation(() => undefined);
    const reporter = new RefuseEmptyRun();

    reporter.onBegin({ shard: { current: 2, total: 2 } }, suiteOf(0));

    await expect(reporter.onEnd()).resolves.toEqual({ status: "failed" });
    expect(stderr).toHaveBeenCalledWith(expect.stringContaining("shard 2/2"));
  });

  it("leaves the verdict of a run that selected tests alone", async () => {
    const reporter = new RefuseEmptyRun();

    reporter.onBegin({ shard: null }, suiteOf(1));

    await expect(reporter.onEnd()).resolves.toBeUndefined();
  });

  it("does not claim the terminal, so Playwright keeps its own progress output", () => {
    expect(new RefuseEmptyRun().printsToStdio()).toBe(false);
  });
});
