import type { FullConfig, Reporter, Suite } from "@playwright/test/reporter";

/**
 * Fails a run that selected no test.
 *
 * Playwright refuses an empty selection by itself, except under `--shard`: there it counts the tests before
 * dividing them, so a shard that receives none passes and reads like one that ran.
 */
export default class RefuseEmptyRun implements Reporter {
  private empty = false;

  onBegin(config: Pick<FullConfig, "shard">, suite: Suite): void {
    this.empty = suite.allTests().length === 0;
    if (!this.empty) return;

    const shard = config.shard ? ` (shard ${config.shard.current}/${config.shard.total})` : "";
    console.error(`No test was selected${shard}: a run that executes nothing must not pass.`);
  }

  async onEnd(): Promise<{ status: "failed" } | undefined> {
    return this.empty ? { status: "failed" } : undefined;
  }

  /** Without this Playwright takes the terminal for claimed and prints no progress of its own. */
  printsToStdio(): boolean {
    return false;
  }
}
