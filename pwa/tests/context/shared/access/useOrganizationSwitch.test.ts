import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, renderHook } from "@testing-library/react";

const { switchOrganization, revalidate, hardNavigate } = vi.hoisted(() => ({
  switchOrganization: vi.fn(),
  revalidate: vi.fn(() => Promise.resolve(true)),
  hardNavigate: vi.fn(),
}));
vi.mock("@/context/shared/dependency-injection/infrastructure/Container", () => ({
  container: { get: () => ({ switchOrganization }) },
}));
vi.mock("@/context/shared/access/application/useSession", () => ({
  useSession: () => ({ revalidate }),
}));
vi.mock("@/context/shared/navigation/infrastructure/hardNavigate", () => ({ hardNavigate }));

import {
  SwitchPhase,
  useOrganizationSwitch,
} from "@/context/shared/access/application/useOrganizationSwitch";
import { pendingOrganizationSwitch } from "@/context/shared/access/application/pendingOrganizationSwitch";
import {
  claimDeparture,
  currentDeparture,
  DepartureReason,
  releaseDeparture,
} from "@/context/shared/navigation/application/departure";
import { HttpError } from "@/context/shared/http-client/domain/HttpError";

const NORTH = {
  id: "0190a001-0000-7000-8000-0000000000a1",
  organizationName: "Norte",
  active: true,
};
const SOUTH = {
  id: "0190a001-0000-7000-8000-0000000000a2",
  organizationName: "Sur",
  active: false,
};

function refused(status: number, type: string): HttpError {
  return new HttpError({
    type,
    title: "Refused",
    status,
    instance: "0190a001-0000-7000-8000-000000000001",
    "correlation-id": "0190a001-0000-7000-8000-000000000002",
  });
}

beforeEach(() => {
  switchOrganization.mockReset().mockResolvedValue(undefined);
  revalidate.mockReset().mockResolvedValue(true);
  hardNavigate.mockReset();
});
afterEach(() => releaseDeparture());

describe("useOrganizationSwitch", () => {
  it("owns the departure before it asks, and loads the destination once the server agreed", async () => {
    let heldWhileAsking: DepartureReason | null = null;
    switchOrganization.mockImplementation(async () => {
      heldWhileAsking = currentDeparture();
    });
    const { result } = renderHook(() => useOrganizationSwitch("/backoffice"));

    await act(() => result.current.switchTo(SOUTH));

    expect(heldWhileAsking).toBe(DepartureReason.ORGANIZATION_SWITCH);
    expect(switchOrganization).toHaveBeenCalledWith(SOUTH);
    expect(hardNavigate).toHaveBeenCalledWith("/backoffice", expect.any(Function));
    expect(result.current).toMatchObject({ phase: SwitchPhase.SWITCHING, target: SOUTH });
    expect(currentDeparture()).toBe(DepartureReason.ORGANIZATION_SWITCH);
  });

  it.each([
    ["agrees", (resolve: () => void) => resolve()],
    [
      "refuses",
      (_: () => void, reject: (why: Error) => void) => reject(refused(404, "membership-not-found")),
    ],
  ])("lets whoever ends the session wait until the server %s", async (_what, answer) => {
    let settle!: () => void;
    switchOrganization.mockReturnValue(
      new Promise<void>((resolve, reject) => (settle = () => answer(resolve, reject))),
    );
    const { result } = renderHook(() => useOrganizationSwitch("/backoffice"));
    expect(pendingOrganizationSwitch()).toBeNull();

    await act(async () => {
      const switched = result.current.switchTo(SOUTH);
      const waiting = pendingOrganizationSwitch();
      expect(waiting).not.toBeNull();
      settle();
      await expect(waiting).resolves.toBeUndefined();
      await switched;
    });

    expect(pendingOrganizationSwitch()).toBeNull();
  });

  it("asks once, however many times it is pressed", async () => {
    let answer!: () => void;
    switchOrganization.mockReturnValue(new Promise<void>((resolve) => (answer = resolve)));
    const { result } = renderHook(() => useOrganizationSwitch("/backoffice"));

    await act(async () => {
      const first = result.current.switchTo(SOUTH);
      await result.current.switchTo(NORTH);
      answer();
      await first;
    });

    expect(switchOrganization).toHaveBeenCalledTimes(1);
  });

  it.each([
    ["the membership is gone", refused(404, "membership-not-found")],
    ["the network fails", refused(0, "network-error")],
    ["another tab moved first", refused(409, "active-membership-changed")],
  ])("stays, says so and asks what the session is when %s", async (_what, failure) => {
    switchOrganization.mockRejectedValue(failure);
    // Released first: what the check finds may have to load the page, which needs the departure free.
    revalidate.mockImplementation(async () => {
      expect(currentDeparture()).toBeNull();
      return false;
    });
    const { result } = renderHook(() => useOrganizationSwitch("/backoffice"));

    await act(() => result.current.switchTo(SOUTH));

    expect(result.current).toMatchObject({ phase: SwitchPhase.IDLE, problem: failure.problem });
    expect(revalidate).toHaveBeenCalledTimes(1);
    expect(hardNavigate).not.toHaveBeenCalled();

    act(() => result.current.dismissProblem());
    expect(result.current.problem).toBeNull();
  });

  it("shows no error of its own over a session that ended", async () => {
    switchOrganization.mockRejectedValue(refused(401, "session-expired"));
    const { result } = renderHook(() => useOrganizationSwitch("/backoffice"));

    await act(() => result.current.switchTo(SOUTH));

    expect(result.current.problem).toBeNull();
    expect(revalidate).toHaveBeenCalledTimes(1);
  });

  it("never gives the page back once the session moved, and offers to load it again", async () => {
    hardNavigate.mockImplementationOnce((_url, onStayed) => onStayed("not-committed"));
    const { result } = renderHook(() => useOrganizationSwitch("/backoffice"));

    await act(() => result.current.switchTo(SOUTH));

    expect(result.current).toMatchObject({ phase: SwitchPhase.STALLED, target: SOUTH });
    expect(currentDeparture()).toBe(DepartureReason.ORGANIZATION_SWITCH);

    act(() => result.current.load());
    expect(hardNavigate).toHaveBeenCalledTimes(2);
    expect(result.current.phase).toBe(SwitchPhase.SWITCHING);
  });

  it("does not start while the page is already leaving", async () => {
    claimDeparture(DepartureReason.SIGN_OUT);
    const { result } = renderHook(() => useOrganizationSwitch("/backoffice"));

    await act(() => result.current.switchTo(SOUTH));

    expect(switchOrganization).not.toHaveBeenCalled();
    expect(currentDeparture()).toBe(DepartureReason.SIGN_OUT);
  });
});
