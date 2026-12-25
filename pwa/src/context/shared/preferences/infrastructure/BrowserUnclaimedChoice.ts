import type { UnclaimedChoice } from "../domain/UnclaimedChoice";

/**
 * A marker in localStorage, one per preference. It holds no value and never whose choice it was:
 * nothing kept in the browser names a person. Where the browser refuses storage the marker lasts
 * as long as the page: a choice from an earlier visit is then not adopted by an account, rather than
 * adopted by the wrong one.
 */
export class BrowserUnclaimedChoice implements UnclaimedChoice {
  private readonly key: string;

  /** Stands in for a marker the browser refused to keep. */
  private unstored = false;

  constructor(preference: "theme" | "language") {
    this.key = `erpify:${preference}-unclaimed`;
  }

  isUnclaimed(): boolean {
    if (this.unstored) return true;
    try {
      return globalThis.localStorage.getItem(this.key) !== null;
    } catch {
      return false;
    }
  }

  markUnclaimed(): void {
    try {
      globalThis.localStorage.setItem(this.key, "1");
    } catch {
      this.unstored = true;
    }
  }

  claim(): void {
    this.unstored = false;
    try {
      globalThis.localStorage.removeItem(this.key);
    } catch {
      // Storage refused: there is no marker to remove.
    }
  }
}
