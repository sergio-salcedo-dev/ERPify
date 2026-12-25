import type { FullConfig, FullResult, Reporter, Suite } from "@playwright/test/reporter";

/**
 * Fails a shard that would pass having selected no test.
 *
 * Playwright refuses an empty selection by itself, except under `--shard`: there it counts the tests before
 * dividing them, so a shard that receives none passes and reads like one that ran. An empty run without a shard is
 * left to Playwright, which lets `--only-changed` and `--pass-with-no-tests` through, and a run that already failed
 * keeps its own error as the last word.
 */
export default class RefuseEmptyRun implements Reporter {
  private emptyShard: FullConfig["shard"] = null;

  onBegin(config: Pick<FullConfig, "shard">, suite: Suite): void {
    this.emptyShard = suite.allTests().length === 0 ? config.shard : null;
  }

  async onEnd(result: Pick<FullResult, "status">): Promise<{ status: "failed" } | undefined> {
    if (this.emptyShard === null || result.status !== "passed") return undefined;

    const { current, total } = this.emptyShard;
    console.error(
      `No test was selected (shard ${current}/${total}): a shard that executes nothing must not pass.`,
    );
    return { status: "failed" };
  }

  /** Without this Playwright takes the terminal for claimed and prints no progress of its own. */
  printsToStdio(): boolean {
    return false;
  }
}
