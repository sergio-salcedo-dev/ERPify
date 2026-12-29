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
  isPageKept,
  loadForMovedSession,
  reloadForMovedSession,
} from "@/context/shared/navigation/infrastructure/movedSession";
import { endHeldMove, isMoveHeld } from "@/context/shared/navigation/application/heldMove";
import {
  holdCredentialReplacementReload,
  resetCredentialReplacementForTests,
} from "@/context/shared/navigation/infrastructure/credentialReplacement";
import { registerUnsavedWork } from "@/context/shared/navigation/application/unsavedWork";

beforeEach(() => {
  hardNavigate.mockReset();
  globalThis.history.replaceState(null, "", "/backoffice/banks?after=0190");
});
afterEach(() => {
  releaseDeparture();
  endHeldMove();
  resetCredentialReplacementForTests();
});

describe("isPageKept", () => {
  it("answers for a change on its way before what is unsaved, and is asked again when that ends", () => {
    const saved = registerUnsavedWork(() => true);
    const release = holdCredentialReplacementReload();
    const onceFree = vi.fn(() => expect(isPageKept(onceFree)).toBe(true));

    expect(isPageKept(onceFree)).toBe(true);
    expect(isMoveHeld()).toBe(false);

    release();
    expect(onceFree).toHaveBeenCalledTimes(1);
    expect(isMoveHeld()).toBe(true);
    saved();
  });

  it("raises no notice on a page that is already leaving", () => {
    const saved = registerUnsavedWork(() => true);
    claimDeparture(DepartureReason.SIGN_OUT);

    expect(isPageKept(vi.fn())).toBe(true);
    expect(isMoveHeld()).toBe(false);
    saved();
  });

  it("goes on keeping a page it already held, for as long as something is unsaved", () => {
    const saved = registerUnsavedWork(() => true);
    isPageKept(vi.fn());

    expect(isPageKept(vi.fn())).toBe(true);
    saved();
    expect(isPageKept(vi.fn())).toBe(false);
  });

  it("lets go of a page with nothing to lose", () => {
    expect(isPageKept(vi.fn())).toBe(false);
  });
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

    endHeldMove();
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
