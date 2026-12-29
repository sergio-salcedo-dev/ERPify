import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, screen } from "@testing-library/react";
import { renderWithIntl } from "../../../_intl";
import { SessionExpiryCurtain } from "@/context/shared/access/infrastructure/ui/SessionExpiryCurtain";
import {
  claimDeparture,
  currentDeparture,
  releaseDeparture,
  DepartureReason,
} from "@/context/shared/navigation/application/departure";
import {
  FetchHttpClient,
  resetExpiryBounceBudget,
} from "@/context/shared/http-client/infrastructure/FetchHttpClient";
import { HttpStatus } from "@/context/shared/http-client/domain/HttpStatus";
import { hardNavigate } from "@/context/shared/navigation/infrastructure/hardNavigate";
import { Routes } from "@/context/shared/routing/domain/Routes";

const { dismissAll } = vi.hoisted(() => ({ dismissAll: vi.fn() }));

vi.mock("@/context/shared/notification/infrastructure/Toast", () => ({
  toastNotifier: { dismissAll, success: vi.fn(), error: vi.fn(), info: vi.fn(), warning: vi.fn() },
}));

const route = vi.hoisted(() => ({ pathname: "/backoffice" }));
vi.mock("next/navigation", () => ({ usePathname: () => route.pathname }));

const CHILD = "session-expiry-test__child";

describe("SessionExpiryCurtain", () => {
  beforeEach(() => {
    releaseDeparture();
    route.pathname = "/backoffice";
    resetExpiryBounceBudget();
    dismissAll.mockClear();
  });

  // The departure claim is reset in beforeEach, never here: Testing Library unmounts in its
  // own afterEach, and releasing the claim while the tree is still mounted updates a component
  // outside act(). hardNavigate's SEPARATE single-flight claim is a different piece of module
  // state that `releaseDeparture()` never touches, so it needs its own release — a
  // `pagehide`/`persisted: false` dispatch is a no-op when nothing is in flight, and disarms
  // whatever is otherwise, the same way an actual navigation commit would (lighter than
  // hardNavigate.test.ts's module reset for the same reason noted there: this file never holds
  // a claim across a simulated pause).
  afterEach(() => {
    globalThis.dispatchEvent(new PageTransitionEvent("pagehide", { persisted: false }));
    vi.unstubAllGlobals();
  });

  it("is not there until a bounce starts", () => {
    renderWithIntl(
      <SessionExpiryCurtain>
        <p data-testid={CHILD}>Section content</p>
      </SessionExpiryCurtain>,
    );

    expect(screen.getByTestId(CHILD)).toBeInTheDocument();
    expect(screen.queryByTestId("session-expiry__curtain")).toBeNull();
  });

  it("replaces the application once the document is leaving", () => {
    renderWithIntl(
      <SessionExpiryCurtain>
        <p data-testid={CHILD}>Section content</p>
      </SessionExpiryCurtain>,
    );

    act(() => {
      claimDeparture(DepartureReason.SESSION_EXPIRED);
    });

    // The point is the ABSENCE: whatever error UI the 401 was about to paint has nowhere to
    // render, on every surface at once, without a single caller learning a new failure shape.
    expect(screen.queryByTestId(CHILD)).toBeNull();
    expect(screen.getByTestId("session-expiry__message")).toBeInTheDocument();
    // Not a bare message in a div. Unmounting the whole tree destroys whatever control raised
    // the 401, so focus falls to <body>; and a live region mounted ALREADY carrying its text is
    // the classic non-announcement — readers register it on insertion and speak later mutations.
    // `role="alert"` is the one role browsers fire on insertion itself.
    expect(screen.getByRole("alert")).toHaveTextContent("Your session expired");
    expect(screen.getByRole("heading", { level: 1 })).toBeInTheDocument();
    expect(screen.getByTestId("session-expiry__curtain")).toHaveFocus();
    // `dismissAll()` only clears what's visible at the instant the bounce starts — a toast
    // raised after that (an unrelated interaction's own failure toast, arriving seconds
    // later) needs a stacking guarantee, not a timing one, to stay from painting on top of
    // a screen whose whole point is to be the only thing visible.
    expect(screen.getByTestId("session-expiry__curtain")).toHaveClass("fixed", "z-[2147483647]");
    // The bound the user holds, rather than the one they wait out: a navigation that never
    // commits would otherwise leave them on a screen with no controls at all.
    expect(screen.getByTestId("session-expiry__sign-in")).toHaveAttribute("href", "/login");
    // The toast viewport is global infrastructure that no longer unmounts with this tree, so
    // a stale toast has to be cleared explicitly instead of hidden by an incidental unmount.
    expect(dismissAll).toHaveBeenCalledTimes(1);
  });

  it("gives the application back when the navigation never committed", () => {
    renderWithIntl(
      <SessionExpiryCurtain>
        <p data-testid={CHILD}>Section content</p>
      </SessionExpiryCurtain>,
    );

    act(() => {
      claimDeparture(DepartureReason.SESSION_EXPIRED);
    });
    act(() => {
      releaseDeparture();
    });

    // Without this direction the curtain is a worse bug than the flash it replaces: an ignored
    // navigation would leave the application blanked, permanently, with no route away.
    expect(screen.getByTestId(CHILD)).toBeInTheDocument();
    expect(screen.queryByTestId("session-expiry__curtain")).toBeNull();
  });

  it("lifts once its link has led to the sign-in page, and is not there for whoever signs in", () => {
    const tree = () => (
      <SessionExpiryCurtain>
        <p data-testid={CHILD}>Section content</p>
      </SessionExpiryCurtain>
    );
    const { rerender } = renderWithIntl(tree());
    act(() => {
      claimDeparture(DepartureReason.SESSION_EXPIRED);
    });
    expect(screen.queryByTestId(CHILD)).toBeNull();

    route.pathname = "/login";
    rerender(tree());
    expect(screen.getByTestId(CHILD)).toBeInTheDocument();

    route.pathname = "/backoffice";
    rerender(tree());
    expect(screen.getByTestId(CHILD)).toBeInTheDocument();
    expect(currentDeparture()).toBeNull();
  });

  it("goes up on a real 401 travelling through the transport", async () => {
    // The seam the other cases stub. The curtain is only worth anything if the adapter that
    // detects the expiry and the component that renders it agree on the same fact — and they
    // are three modules apart, with nothing but this test reading them together.
    vi.stubGlobal("location", {
      pathname: "/backoffice/banks",
      search: "",
      replace: vi.fn(),
    });
    vi.spyOn(globalThis, "fetch").mockResolvedValue(
      new Response(
        JSON.stringify({
          type: "session-expired",
          title: "Session expired.",
          status: HttpStatus.UNAUTHORIZED,
          instance: "01H-instance",
          "correlation-id": "01H-correlation",
        }),
        {
          status: HttpStatus.UNAUTHORIZED,
          headers: new Headers({ "Content-Type": "application/problem+json" }),
        },
      ),
    );

    renderWithIntl(
      <SessionExpiryCurtain>
        <p data-testid={CHILD}>Section content</p>
      </SessionExpiryCurtain>,
    );

    let raised: unknown;
    await act(async () => {
      raised = await new FetchHttpClient()
        .get("/api/v1/backoffice/banks")
        .then(() => undefined)
        .catch((error: unknown) => error);
    });

    // The 401 still throws, unchanged: the HTTP contract is what this fix deliberately did NOT
    // touch — the error simply has nowhere left to render.
    expect(raised).toMatchObject({ problem: { status: HttpStatus.UNAUTHORIZED } });
    expect(screen.queryByTestId(CHILD)).toBeNull();
    expect(screen.getByTestId("session-expiry__curtain")).toBeInTheDocument();
  });

  it("paints when superseded, because the suppression contract is unconditional", () => {
    // Something else (sign-out, in the real race) already owns hardNavigate's one sanctioned sink
    // when the session-expiry bounce is attempted. The contract this component and
    // `FetchHttpClient` both state in prose is that the 401 which started the bounce has nowhere
    // to render — and a contract that holds except when another caller happens to hold the sink
    // is not the contract, it is a coincidence. What makes it unconditional is that `superseded`
    // is reported when the race is DECIDED, not when it is joined: `releaseDeparture` does not run
    // in this tick, so React renders the SESSION_EXPIRED reason it was always owed.
    vi.stubGlobal("location", { pathname: "/backoffice/banks", search: "", replace: vi.fn() });
    hardNavigate(Routes.HOME, vi.fn());

    renderWithIntl(
      <SessionExpiryCurtain>
        <p data-testid={CHILD}>Section content</p>
      </SessionExpiryCurtain>,
    );

    act(() => {
      claimDeparture(DepartureReason.SESSION_EXPIRED);
      hardNavigate(`${Routes.LOGIN}?reason=session-expired`, releaseDeparture);
    });

    expect(screen.getByTestId("session-expiry__curtain")).toBeInTheDocument();
    expect(screen.queryByTestId(CHILD)).toBeNull();
    expect(dismissAll).toHaveBeenCalled();
  });

  // A sign-out is a departure too, and it must not raise this: the user asked to leave, the
  // layout owns that interaction's feedback, and "your session expired" is the one thing it did
  // not do. Before the claim carried a reason there was nothing here to tell the two apart.
  it("stays down while the departure is a sign-out", () => {
    renderWithIntl(
      <SessionExpiryCurtain>
        <p data-testid={CHILD}>Section content</p>
      </SessionExpiryCurtain>,
    );

    act(() => {
      claimDeparture(DepartureReason.SIGN_OUT);
    });

    expect(screen.getByTestId(CHILD)).toBeInTheDocument();
    expect(screen.queryByTestId("session-expiry__curtain")).toBeNull();
  });
});
