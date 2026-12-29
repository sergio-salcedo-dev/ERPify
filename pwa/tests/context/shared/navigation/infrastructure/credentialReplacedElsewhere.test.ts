import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import {
  announceCredentialReplacement,
  markCredentialReplaced,
  mayBeTheSessionBefore,
  rememberCredentialReplacement,
  REPLACEMENT_OUTCOME_WAIT_MS,
  ReplacementOutcome,
  resetCredentialReplacementForTests,
  watchCredentialReplacedElsewhere,
} from "@/context/shared/navigation/infrastructure/credentialReplacement";

const KEY = "erpify:credential-replaced";
const ANNOUNCEMENT = "erpify:credential-replacing";

let stop: (() => void) | undefined;

function storageEvent(key: string): void {
  globalThis.dispatchEvent(new StorageEvent("storage", { key }));
}

function replacedInAnotherTab(at: number): void {
  localStorage.setItem(KEY, String(at));
  storageEvent(KEY);
}

/** Lets what a chance started settle. */
async function settled(): Promise<void> {
  await Promise.resolve();
  await Promise.resolve();
  await Promise.resolve();
}

beforeEach(() => {
  localStorage.clear();
  resetCredentialReplacementForTests();
});

afterEach(() => {
  stop?.();
  stop = undefined;
  vi.useRealTimers();
});

describe("a session replaced in another tab", () => {
  it("is followed at once, and once", async () => {
    const follow = vi.fn(async () => true);
    stop = watchCredentialReplacedElsewhere(follow);

    replacedInAnotherTab(1_000);
    await settled();
    document.dispatchEvent(new Event("visibilitychange"));

    expect(follow).toHaveBeenCalledTimes(1);
  });

  it.each(["pageshow", "focus", "online"])(
    "is asked about again on %s, until it is known what became of it",
    async (chance) => {
      const follow = vi.fn(async () => false);
      stop = watchCredentialReplacedElsewhere(follow);
      replacedInAnotherTab(1_000);
      await settled();

      globalThis.dispatchEvent(new Event(chance));
      await settled();
      expect(follow).toHaveBeenCalledTimes(2);

      follow.mockResolvedValue(true);
      globalThis.dispatchEvent(new Event(chance));
      await settled();
      globalThis.dispatchEvent(new Event(chance));
      expect(follow).toHaveBeenCalledTimes(3);
    },
  );

  it("is followed though it happened after the session was read and before anybody watched", async () => {
    rememberCredentialReplacement(null, true);
    localStorage.setItem(KEY, "1000");
    const follow = vi.fn(async () => true);

    stop = watchCredentialReplacedElsewhere(follow);

    expect(follow).toHaveBeenCalledTimes(1);
  });

  it("is followed again when another comes while the first is being asked about", async () => {
    let answer!: (decided: boolean) => void;
    const follow = vi
      .fn<() => Promise<boolean>>()
      .mockImplementationOnce(() => new Promise((resolve) => (answer = resolve)))
      .mockResolvedValue(true);
    stop = watchCredentialReplacedElsewhere(follow);
    replacedInAnotherTab(1_000);
    replacedInAnotherTab(2_000);
    expect(follow).toHaveBeenCalledTimes(1);

    answer(true);
    await settled();

    expect(follow).toHaveBeenCalledTimes(2);
  });

  it("is not a mark the session was read after, nor the page's own", async () => {
    localStorage.setItem(KEY, "1000");
    rememberCredentialReplacement(1_000, true);
    const follow = vi.fn(async () => true);
    stop = watchCredentialReplacedElsewhere(follow);

    document.dispatchEvent(new Event("visibilitychange"));
    markCredentialReplaced(2_000);
    document.dispatchEvent(new Event("visibilitychange"));

    expect(follow).not.toHaveBeenCalled();
  });

  it("is nothing while only announced, nor when refused, nor after stopping", () => {
    const follow = vi.fn(async () => true);
    stop = watchCredentialReplacedElsewhere(follow);

    const settle = announceCredentialReplacement();
    storageEvent(ANNOUNCEMENT);
    settle(ReplacementOutcome.REFUSED);
    storageEvent(ANNOUNCEMENT);
    stop();
    replacedInAnotherTab(4_000);

    expect(follow).not.toHaveBeenCalled();
  });
});

describe("a 401 around a replacement", () => {
  it("is the end of the session when there was none, or long ago", async () => {
    expect(await mayBeTheSessionBefore()).toBe(false);

    localStorage.setItem(KEY, String(Date.now() - 31_000));
    expect(await mayBeTheSessionBefore()).toBe(false);
  });

  it("waits for the outcome of one that is only announced", async () => {
    localStorage.setItem(ANNOUNCEMENT, String(Date.now()));
    const isBefore = vi.fn();
    void mayBeTheSessionBefore().then(isBefore);
    await settled();
    expect(isBefore).not.toHaveBeenCalled();

    localStorage.removeItem(ANNOUNCEMENT);
    replacedInAnotherTab(Date.now());
    await settled();

    expect(isBefore).toHaveBeenCalledWith(true);
  });

  it("does not wait for ever for a tab that was closed before it knew", async () => {
    vi.useFakeTimers();
    localStorage.setItem(ANNOUNCEMENT, String(Date.now()));
    const isBefore = vi.fn();
    void mayBeTheSessionBefore().then(isBefore);

    await vi.advanceTimersByTimeAsync(REPLACEMENT_OUTCOME_WAIT_MS);

    expect(isBefore).toHaveBeenCalledWith(true);
  });
});
