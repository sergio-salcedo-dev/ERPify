import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import {
  markCredentialReplaced,
  resetCredentialReplacementForTests,
  watchCredentialReplacedElsewhere,
} from "@/context/shared/navigation/infrastructure/credentialReplacement";

const KEY = "erpify:credential-replaced";

let stop: (() => void) | undefined;

function replacedInAnotherTab(at: number): void {
  localStorage.setItem(KEY, String(at));
  globalThis.dispatchEvent(new StorageEvent("storage", { key: KEY, newValue: String(at) }));
}

beforeEach(() => {
  localStorage.clear();
  resetCredentialReplacementForTests();
});

afterEach(() => {
  stop?.();
  stop = undefined;
});

describe("a session replaced in another tab", () => {
  it("is told at once, and once", () => {
    const onReplaced = vi.fn();
    stop = watchCredentialReplacedElsewhere(onReplaced);

    replacedInAnotherTab(1_000);
    document.dispatchEvent(new Event("visibilitychange"));

    expect(onReplaced).toHaveBeenCalledTimes(1);
  });

  it("is told on the way back to a page that was frozen and heard no event", () => {
    const onReplaced = vi.fn();
    stop = watchCredentialReplacedElsewhere(onReplaced);

    localStorage.setItem(KEY, "1000");
    globalThis.dispatchEvent(new Event("pageshow"));

    expect(onReplaced).toHaveBeenCalledTimes(1);
  });

  it("is not a mark that was there before this page, nor the page's own", () => {
    localStorage.setItem(KEY, "1000");
    const onReplaced = vi.fn();
    stop = watchCredentialReplacedElsewhere(onReplaced);

    document.dispatchEvent(new Event("visibilitychange"));
    markCredentialReplaced(2_000);
    document.dispatchEvent(new Event("visibilitychange"));

    expect(onReplaced).not.toHaveBeenCalled();

    replacedInAnotherTab(3_000);
    expect(onReplaced).toHaveBeenCalledTimes(1);
  });

  it("is not another key, and nothing is heard after stopping", () => {
    const onReplaced = vi.fn();
    stop = watchCredentialReplacedElsewhere(onReplaced);

    globalThis.dispatchEvent(new StorageEvent("storage", { key: "erpify:theme" }));
    stop();
    replacedInAnotherTab(4_000);

    expect(onReplaced).not.toHaveBeenCalled();
  });
});
