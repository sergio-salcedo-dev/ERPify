import type { FullResult, Suite } from "@playwright/test/reporter";
import { afterEach, beforeEach, describe, expect, it, vi, type MockInstance } from "vitest";
import RefuseEmptyRun from "../e2e/reporters/refuseEmptyRun";

const SHARD = { current: 2, total: 2 };

function suiteOf(count: number): Suite {
  return { allTests: () => Array.from({ length: count }) } as unknown as Suite;
}

describe("RefuseEmptyRun", () => {
  let stderr: MockInstance;

  beforeEach(() => {
    stderr = vi.spyOn(console, "error").mockImplementation(() => undefined);
  });
  afterEach(() => vi.restoreAllMocks());

  it("fails a shard that passed with no test, and names it", async () => {
    const reporter = new RefuseEmptyRun();
    reporter.onBegin({ shard: SHARD }, suiteOf(0));

    await expect(reporter.onEnd({ status: "passed" })).resolves.toEqual({ status: "failed" });
    expect(stderr).toHaveBeenCalledWith(expect.stringContaining("shard 2/2"));
  });

  it.each<[string, typeof SHARD | null, number, FullResult["status"]]>([
    ["a shard that ran tests", SHARD, 1, "passed"],
    ["an empty run without a shard, which Playwright judges itself", null, 0, "passed"],
    ["an empty shard that already failed, whose own error must come last", SHARD, 0, "failed"],
    ["an empty shard that was interrupted", SHARD, 0, "interrupted"],
    ["an empty shard that ran out of time", SHARD, 0, "timedout"],
  ])("leaves the verdict alone for %s", async (_, shard, tests, status) => {
    const reporter = new RefuseEmptyRun();
    reporter.onBegin({ shard }, suiteOf(tests));

    await expect(reporter.onEnd({ status })).resolves.toBeUndefined();
    expect(stderr).not.toHaveBeenCalled();
  });

  it("leaves the verdict alone when the run ended before it began, as a failed load does", async () => {
    await expect(new RefuseEmptyRun().onEnd({ status: "failed" })).resolves.toBeUndefined();
    expect(stderr).not.toHaveBeenCalled();
  });

  it("does not claim the terminal, so Playwright keeps its own progress output", () => {
    expect(new RefuseEmptyRun().printsToStdio()).toBe(false);
  });
});
