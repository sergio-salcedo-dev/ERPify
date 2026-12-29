import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

const { hardNavigate } = vi.hoisted(() => ({ hardNavigate: vi.fn() }));
vi.mock("@/context/shared/navigation/infrastructure/hardNavigate", () => ({ hardNavigate }));

import {
  claimDeparture,
  currentDeparture,
  DepartureReason,
  releaseDeparture,
} from "@/context/shared/navigation/application/departure";
import {
  loadForMovedSession,
  reloadForMovedSession,
} from "@/context/shared/navigation/infrastructure/movedSession";
import { forgetHeldMove, isMoveHeld } from "@/context/shared/navigation/application/heldMove";
import { registerUnsavedWork } from "@/context/shared/navigation/application/unsavedWork";

beforeEach(() => {
  hardNavigate.mockReset();
  globalThis.history.replaceState(null, "", "/backoffice/banks?after=0190");
});
afterEach(() => {
  releaseDeparture();
  forgetHeldMove();
});

describe("reloadForMovedSession", () => {
  it("loads the same page without its query, as a departure of its own", () => {
    reloadForMovedSession();

    expect(hardNavigate).toHaveBeenCalledWith("/backoffice/banks", expect.any(Function));
    expect(currentDeparture()).toBe(DepartureReason.SESSION_MOVED);
  });

  it("gives the page back when it did not leave", () => {
    hardNavigate.mockImplementation((_url, onStayed) => onStayed("not-committed"));

    reloadForMovedSession();

    expect(currentDeparture()).toBeNull();
  });

  it("waits for the person where something is unsaved, and only where they can be told", () => {
    const saved = registerUnsavedWork(() => true);

    reloadForMovedSession();
    expect(isMoveHeld()).toBe(true);
    expect(hardNavigate).not.toHaveBeenCalled();

    globalThis.history.replaceState(null, "", "/reset-password?token=x");
    reloadForMovedSession();
    expect(hardNavigate).toHaveBeenCalledWith("/reset-password?token=x", expect.any(Function));
    saved();
  });

  it("goes when the person says so, and tells them when the page stayed", () => {
    const saved = registerUnsavedWork(() => true);
    const onStayed = vi.fn();
    hardNavigate.mockImplementation((_url, stayed) => stayed("not-committed"));

    loadForMovedSession(onStayed);

    expect(hardNavigate).toHaveBeenCalledTimes(1);
    expect(onStayed).toHaveBeenCalledTimes(1);
    saved();
  });

  it("does not compete with a departure already under way", () => {
    claimDeparture(DepartureReason.SIGN_OUT);

    reloadForMovedSession();

    expect(hardNavigate).not.toHaveBeenCalled();
  });
});
