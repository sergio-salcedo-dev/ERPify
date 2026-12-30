import { act, fireEvent, screen, waitFor, within } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

const { auth, search, logout, revalidate, switchOrganization, hardNavigate, routerReplace } =
  vi.hoisted(() => ({
    auth: { session: null as unknown, status: "authenticated" },
    search: { next: null as string | null },
    logout: vi.fn(() => Promise.resolve()),
    revalidate: vi.fn(() => Promise.resolve(true)),
    switchOrganization: vi.fn(),
    hardNavigate: vi.fn(),
    routerReplace: vi.fn(),
  }));

vi.mock("@/context/shared/access/application/useSession", () => ({
  useSession: () => ({ ...auth, logout, revalidate }),
}));
vi.mock("next/navigation", () => {
  const router = { push: vi.fn(), replace: routerReplace };
  return {
    useRouter: () => router,
    useSearchParams: () => new URLSearchParams(search.next === null ? {} : { next: search.next }),
  };
});
vi.mock("@/context/shared/navigation/infrastructure/hardNavigate", () => ({ hardNavigate }));
vi.mock("@/context/shared/dependency-injection/infrastructure/Container", () => ({
  container: { get: () => ({ switchOrganization }) },
}));

import { SIGN_OUT_WAITS_AFTER_MS } from "@/context/shared/access/application/signOutInTime";
import { ChooseOrganization } from "@/app/(auth)/_components/ChooseOrganization";
import { HttpError } from "@/context/shared/http-client/domain/HttpError";
import {
  currentDeparture,
  DepartureReason,
  releaseDeparture,
} from "@/context/shared/navigation/application/departure";
import shell from "../../../messages/en/shell.json";
import { renderWithIntl } from "../../_intl";
import { memberOf, sessionIn } from "../_organizations";

const refused = (status: number, type: string): HttpError =>
  new HttpError({
    type,
    title: "Refused",
    status,
    instance: "0190a001-0000-7000-8000-000000000001",
    "correlation-id": "0190a001-0000-7000-8000-000000000002",
  });
const owed = (names: readonly string[]) => sessionIn(memberOf(names), { chooseOrganization: true });

beforeEach(() => {
  vi.clearAllMocks();
  switchOrganization.mockReset().mockResolvedValue(undefined);
  hardNavigate.mockReset();
  auth.session = owed(["Norte", "Sur"]);
  auth.status = "authenticated";
  search.next = null;
});
afterEach(() => releaseDeparture());

describe("ChooseOrganization", () => {
  it("asks, puts the reader on the question and offers every organization alike", () => {
    renderWithIntl(<ChooseOrganization />);

    expect(screen.getByRole("heading", { name: "Where do you want to work?" })).toHaveFocus();
    const list = screen.getByRole("list", { name: "Your organizations" });
    expect(within(list).getAllByRole("button")).toHaveLength(2);
    expect(within(list).queryByText("You are here")).toBeNull();
  });

  it.each([
    [null, "/backoffice"],
    ["/backoffice/banks?after=0190#row", "/backoffice/banks"],
    ["https://evil.example/backoffice", "/backoffice"],
    ["/backoffice/../login", "/backoffice"],
    ["/backofficeevil", "/backoffice"],
    ["/status", "/backoffice"],
  ])("goes on from %s to %s, in the organization that was chosen", async (next, destination) => {
    search.next = next;
    renderWithIntl(<ChooseOrganization />);

    await act(async () => fireEvent.click(screen.getByRole("button", { name: "Sur" })));

    expect(switchOrganization.mock.calls[0]?.[0]).toMatchObject({ organizationName: "Sur" });
    expect(hardNavigate).toHaveBeenCalledWith(destination, expect.any(Function));
  });

  it("warns that a page asked for may belong to another organization, and only then", () => {
    search.next = "/backoffice/banks/1";
    const { unmount } = renderWithIntl(<ChooseOrganization />);
    expect(screen.getByText(/you will not find it/)).toBeInTheDocument();
    unmount();

    search.next = "/backoffice";
    renderWithIntl(<ChooseOrganization />);
    expect(screen.queryByText(/you will not find it/)).toBeNull();
  });

  it("can be tried again after a failure", async () => {
    switchOrganization.mockRejectedValueOnce(refused(0, "network-error"));
    renderWithIntl(<ChooseOrganization />);

    await act(async () => fireEvent.click(screen.getByRole("button", { name: "Sur" })));
    expect(screen.getByTestId("choose-organization__error")).toHaveFocus();

    await act(async () => fireEvent.click(screen.getByRole("button", { name: "Sur" })));
    expect(hardNavigate).toHaveBeenCalledTimes(1);
  });

  it("offers to load the page again when it did not load", async () => {
    hardNavigate.mockImplementationOnce((_url, onStayed) => onStayed("not-committed"));
    renderWithIntl(<ChooseOrganization />);

    await act(async () => fireEvent.click(screen.getByRole("button", { name: "Sur" })));
    expect(screen.getByRole("heading", { name: "You now work in Sur" })).toHaveFocus();
    expect(screen.queryByRole("list")).toBeNull();

    fireEvent.click(screen.getByRole("button", { name: "Load the page" }));
    expect(hardNavigate).toHaveBeenCalledTimes(2);
  });

  it("lets the person sign out instead", async () => {
    renderWithIntl(<ChooseOrganization />);

    await act(async () => fireEvent.click(screen.getByRole("button", { name: "Sign out" })));

    expect(logout).toHaveBeenCalledTimes(1);
    await waitFor(() => expect(hardNavigate).toHaveBeenCalledWith("/", expect.any(Function)));
  });

  it("stays and says that somebody may still be signed in when nobody confirmed the sign-out", async () => {
    logout.mockRejectedValueOnce(new Error("offline"));
    renderWithIntl(<ChooseOrganization />);

    await act(async () => fireEvent.click(screen.getByRole("button", { name: "Sign out" })));

    expect(screen.getByRole("alert")).toHaveTextContent("you may still be signed in");
    expect(hardNavigate).not.toHaveBeenCalled();
    expect(currentDeparture()).toBeNull();

    await act(async () => fireEvent.click(screen.getByRole("button", { name: "Sign out" })));
    expect(screen.queryByRole("alert")).toBeNull();
    expect(hardNavigate).toHaveBeenCalledWith("/", expect.any(Function));
  });

  it.each([
    ["another change held the session", 0, "session-change-busy", "You're still signed in"],
    ["the server answered something else", 503, "about:blank", "The server couldn't sign you out"],
  ])("says what helps when %s", async (_why, status, type, words) => {
    logout.mockRejectedValueOnce(refused(status, type));
    renderWithIntl(<ChooseOrganization />);

    await act(async () => fireEvent.click(screen.getByRole("button", { name: "Sign out" })));

    expect(screen.getByRole("alert")).toHaveTextContent(words);
  });

  it("says that it is signing out, and lets nothing else be asked for meanwhile", async () => {
    let settle!: () => void;
    logout.mockReturnValueOnce(new Promise<void>((resolve) => (settle = resolve)));
    renderWithIntl(<ChooseOrganization />);
    const button = screen.getByRole("button", { name: "Sign out" });
    button.focus();

    fireEvent.click(button);
    fireEvent.click(button);
    fireEvent.click(screen.getByRole("button", { name: "Sur" }));

    // Claimed before the server answers: what is refused meanwhile must not say that the session expired.
    expect(currentDeparture()).toBe(DepartureReason.SIGN_OUT);
    expect(logout).toHaveBeenCalledWith(3_000);
    expect(screen.getByRole("status")).toHaveTextContent("Signing out…");
    expect(button).toHaveFocus();
    expect(button).toHaveAttribute("aria-disabled", "true");
    expect(screen.getByRole("button", { name: "Sur" })).toHaveAttribute("aria-disabled", "true");
    expect(logout).toHaveBeenCalledTimes(1);
    expect(switchOrganization).not.toHaveBeenCalled();
    await act(async () => settle());
  });

  it("says that the sign-out waits its turn once the server's time is over", async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true });
    try {
      let settle!: () => void;
      logout.mockReturnValueOnce(new Promise<void>((resolve) => (settle = resolve)));
      renderWithIntl(<ChooseOrganization />);
      fireEvent.click(screen.getByRole("button", { name: "Sign out" }));

      await act(() => vi.advanceTimersByTimeAsync(SIGN_OUT_WAITS_AFTER_MS));

      expect(screen.getByRole("status")).toHaveTextContent(shell.signOut.waiting);
      expect(currentDeparture()).toBe(DepartureReason.SIGN_OUT);
      await act(async () => settle());
      expect(hardNavigate).toHaveBeenCalledWith("/", expect.any(Function));
    } finally {
      vi.useRealTimers();
    }
  });

  it("can be used again when it did not leave after signing out", async () => {
    hardNavigate.mockImplementationOnce((_url, onStayed) => onStayed("not-committed"));
    renderWithIntl(<ChooseOrganization />);
    const button = screen.getByRole("button", { name: "Sign out" });

    await act(async () => fireEvent.click(button));

    expect(button).toHaveAttribute("aria-disabled", "false");
    expect(screen.getByRole("status")).toBeEmptyDOMElement();
    expect(currentDeparture()).toBeNull();
  });

  it("does not sign out while an organization is being opened, nor go on about a sign-out that failed", async () => {
    logout.mockRejectedValueOnce(new Error("offline"));
    renderWithIntl(<ChooseOrganization />);
    const button = screen.getByRole("button", { name: "Sign out" });
    await act(async () => fireEvent.click(button));
    expect(screen.getByRole("alert")).toBeInTheDocument();
    let settle!: () => void;
    switchOrganization.mockReturnValueOnce(new Promise<void>((resolve) => (settle = resolve)));

    fireEvent.click(screen.getByRole("button", { name: "Sur" }));

    expect(screen.queryByRole("alert")).toBeNull();
    expect(button).toHaveAttribute("aria-disabled", "true");
    fireEvent.click(button);
    expect(logout).toHaveBeenCalledTimes(1);
    await act(async () => settle());
  });

  it("keeps the search as it is while an organization is being opened", async () => {
    auth.session = owed(Array.from({ length: 9 }, (_, n) => `Obra ${n + 1}`));
    let settle!: () => void;
    switchOrganization.mockReturnValueOnce(new Promise<void>((resolve) => (settle = resolve)));
    renderWithIntl(<ChooseOrganization />);
    const filter = screen.getByTestId("organization-list__filter");
    expect(filter).not.toHaveAttribute("readonly");

    fireEvent.click(screen.getByRole("button", { name: "Obra 2" }));

    expect(filter).toHaveAttribute("readonly");
    await act(async () => settle());
  });

  it.each([
    ["with nothing to choose from", owed([])],
    ["with one organization", owed(["Norte"])],
    ["who already chose", sessionIn(memberOf(["Norte", "Sur"]))],
  ])("asks nothing of somebody %s", (_who, session) => {
    auth.session = session;
    renderWithIntl(<ChooseOrganization />);

    expect(screen.queryByRole("list")).toBeNull();
    expect(routerReplace).toHaveBeenCalledWith("/backoffice");
  });

  it("sends somebody who is signed out to sign in", () => {
    auth.session = null;
    auth.status = "unauthenticated";
    renderWithIntl(<ChooseOrganization />);

    expect(routerReplace).toHaveBeenCalledWith(expect.stringMatching(/^\/login\?next=/));
  });
});
