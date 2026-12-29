import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

const { hardNavigate } = vi.hoisted(() => ({ hardNavigate: vi.fn() }));
vi.mock("@/context/shared/navigation/infrastructure/hardNavigate", () => ({ hardNavigate }));

import {
  claimDeparture,
  currentDeparture,
  DepartureReason,
  releaseDeparture,
} from "@/context/shared/navigation/application/departure";
import { reloadForMovedSession } from "@/context/shared/navigation/infrastructure/movedSession";

beforeEach(() => {
  hardNavigate.mockReset();
  globalThis.history.replaceState(null, "", "/backoffice/banks?after=0190");
});
afterEach(() => releaseDeparture());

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

  it("does not compete with a departure already under way", () => {
    claimDeparture(DepartureReason.SIGN_OUT);

    reloadForMovedSession();

    expect(hardNavigate).not.toHaveBeenCalled();
  });
});
