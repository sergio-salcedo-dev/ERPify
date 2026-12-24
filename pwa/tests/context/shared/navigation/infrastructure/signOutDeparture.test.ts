import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import type * as Departure from "@/context/shared/navigation/application/departure";
import type { hardNavigate as HardNavigateFn } from "@/context/shared/navigation/infrastructure/hardNavigate";
import type { beginSignOutDeparture as BeginFn } from "@/context/shared/navigation/infrastructure/signOutDeparture";

const LOGIN = "/login?reason=session-expired";

describe("beginSignOutDeparture", () => {
  let replace: ReturnType<typeof vi.fn>;
  let departure: typeof Departure;
  let hardNavigate: typeof HardNavigateFn;
  let beginSignOutDeparture: typeof BeginFn;
  let commitBudgetMs: number;

  beforeEach(async () => {
    vi.useFakeTimers();
    replace = vi.fn();
    vi.stubGlobal("location", { pathname: "/backoffice", search: "", replace });
    // The claim and the sink are module state: a fresh set per test, all three from one registry.
    vi.resetModules();
    departure = await import("@/context/shared/navigation/application/departure");
    const navigation = await import("@/context/shared/navigation/infrastructure/hardNavigate");
    hardNavigate = navigation.hardNavigate;
    commitBudgetMs = navigation.NAVIGATION_COMMIT_BUDGET_MS;
    ({ beginSignOutDeparture } =
      await import("@/context/shared/navigation/infrastructure/signOutDeparture"));
  });

  afterEach(() => {
    vi.restoreAllMocks();
    vi.useRealTimers();
    vi.unstubAllGlobals();
  });

  it("stops waiting for the claim once its own navigation was refused", () => {
    const { claimDeparture, currentDeparture, releaseDeparture, DepartureReason } = departure;
    const hidden = vi.spyOn(document, "hidden", "get");
    // A bounce the tab is hidden for holds the departure, so the sign-out does not win it.
    hidden.mockReturnValue(true);
    claimDeparture(DepartureReason.SESSION_EXPIRED);
    hardNavigate(LOGIN, releaseDeparture);
    const leaving = beginSignOutDeparture();

    replace.mockImplementation(() => {
      throw new Error("navigation refused");
    });
    const onStayed = vi.fn();
    leaving.leave("/", onStayed);
    expect(onStayed).toHaveBeenCalledWith("refused");

    // The bounce runs out its budget and lets go. The sign-out is over: a claim taken now would
    // have no navigation left to release it, and every later 401 would be swallowed for good.
    hidden.mockReturnValue(false);
    document.dispatchEvent(new Event("visibilitychange"));
    vi.advanceTimersByTime(commitBudgetMs);

    expect(currentDeparture()).toBeNull();
    expect(claimDeparture(DepartureReason.SESSION_EXPIRED)).toBe(true);
  });

  it("releases what it won even when the caller's own report throws", () => {
    const { currentDeparture, DepartureReason } = departure;
    const leaving = beginSignOutDeparture();
    expect(currentDeparture()).toBe(DepartureReason.SIGN_OUT);

    leaving.leave("/", () => {
      throw new Error("the report failed");
    });

    expect(() => vi.advanceTimersByTime(commitBudgetMs)).toThrow("the report failed");
    expect(currentDeparture()).toBeNull();
  });

  it("does not take back a departure it won at the click and somebody else released", () => {
    const { currentDeparture, releaseDeparture, DepartureReason } = departure;
    beginSignOutDeparture();
    expect(currentDeparture()).toBe(DepartureReason.SIGN_OUT);

    releaseDeparture();

    expect(currentDeparture()).toBeNull();
  });
});
