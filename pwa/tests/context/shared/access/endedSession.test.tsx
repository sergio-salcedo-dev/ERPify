import { act, fireEvent, screen, waitFor } from "@testing-library/react";
import { useState, type ReactNode } from "react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { renderWithIntl } from "../../../_intl";
import { memberOf, sessionIn } from "../../../app/_organizations";

/** The real provider, guard, adapter and hold together: which of them lets go of a page is what is asked here. */
const { authorize, me, post, hardNavigate, replace } = vi.hoisted(() => ({
  authorize: vi.fn(async () => ({ data: { collection: "urn:test:topic" } })),
  me: vi.fn(),
  post: vi.fn(),
  hardNavigate: vi.fn(),
  replace: vi.fn(),
}));
vi.mock("@/context/shared/dependency-injection/infrastructure/Container", async () => {
  const { ApiSessionsRepository } =
    await import("@/context/shared/access/infrastructure/ApiSessionsRepository");
  const sessions = new ApiSessionsRepository({ post } as never);
  return {
    container: {
      get: (key: string) => {
        if (key === "HttpClient") return { get: authorize };
        return key === "IdentityRepository" ? { me } : sessions;
      },
    },
  };
});
vi.mock("@/context/shared/observability/infrastructure", () => ({
  telemetry: { warn: vi.fn(), error: vi.fn() },
}));
vi.mock("@/context/shared/navigation/infrastructure/hardNavigate", () => ({ hardNavigate }));
vi.mock("next/navigation", () => {
  const router = { replace };
  return { useRouter: () => router, usePathname: () => "/backoffice/banks/new" };
});

import { CurrentPasswordDialog } from "@/app/backoffice/_components/CurrentPasswordDialog";
import { MovedSessionNotice } from "@/app/backoffice/_components/MovedSessionNotice";
import { useOrganizationSwitch } from "@/context/shared/access/application/useOrganizationSwitch";
import { useSession } from "@/context/shared/access/application/useSession";
import { AuthProvider } from "@/context/shared/access/infrastructure/ui/AuthProvider";
import { RequireAuth } from "@/context/shared/access/infrastructure/ui/RequireAuth";
import { HttpError } from "@/context/shared/http-client/domain/HttpError";
import { mercureSubscriber } from "@/context/shared/real-time/infrastructure/BrowserMercureSubscriber";
import { useMercureRealtime } from "@/context/shared/real-time/infrastructure/useMercureRealtime";
import { forgetSessionTag } from "@/context/shared/http-client/infrastructure/sessionTag";
import { releaseDeparture } from "@/context/shared/navigation/application/departure";
import {
  endHeldMove,
  isMoveHeld,
  isSessionGone,
} from "@/context/shared/navigation/application/heldMove";
import { useUnsavedWork } from "@/context/shared/navigation/application/useUnsavedWork";
import {
  holdCredentialReplacementReload,
  resetCredentialReplacementForTests,
} from "@/context/shared/navigation/infrastructure/credentialReplacement";

const [NORTH, SOUTH] = memberOf(["Norte", "Sur"]);
const IN_NORTH = sessionIn([NORTH, SOUTH]).user;

function Page() {
  const [draft, setDraft] = useState("");
  useUnsavedWork(draft !== "");
  const { switchTo } = useOrganizationSwitch("/backoffice");
  return (
    <>
      <MovedSessionNotice />
      <input aria-label="Name" value={draft} onChange={(event) => setDraft(event.target.value)} />
      <button type="button" onClick={() => void switchTo(SOUTH)}>
        switch
      </button>
    </>
  );
}

/** The sign-in page of the same document, which the guard leads to without loading another. */
function SignIn() {
  const { login } = useSession();
  return (
    <button type="button" onClick={() => void login()}>
      sign in
    </button>
  );
}

function Feed() {
  useMercureRealtime<unknown>({
    topics: [{ name: "collection" }],
    authorizePath: "/api/v1/test/realtime/authorize",
    parse: () => null,
    onEvent: () => undefined,
    scope: "realtime:test",
  });
  return null;
}

async function open(besides: ReactNode = null): Promise<void> {
  me.mockResolvedValueOnce(IN_NORTH);
  renderWithIntl(
    <AuthProvider>
      <RequireAuth>
        <Page />
        <Feed />
        {besides}
      </RequireAuth>
      <SignIn />
    </AuthProvider>,
  );
  await screen.findByLabelText("Name");
}

function offline(): HttpError {
  return new HttpError({
    type: "network-error",
    title: "Offline",
    status: 0,
    instance: "0190a001-0000-7000-8000-000000000001",
    "correlation-id": "0190a001-0000-7000-8000-000000000002",
  });
}

async function anotherTabReplacesTheSession(): Promise<void> {
  localStorage.setItem("erpify:credential-replaced", String(Date.now()));
  await act(async () => void globalThis.dispatchEvent(new Event("storage")));
}

beforeEach(() => {
  vi.clearAllMocks();
  me.mockReset();
  localStorage.clear();
  resetCredentialReplacementForTests();
  forgetSessionTag();
  endHeldMove();
  globalThis.history.replaceState(null, "", "/backoffice/banks/new");
});
afterEach(() => releaseDeparture());

describe("a page whose session ended in another tab", () => {
  it("keeps what somebody typed in sight, and loads again only when they ask", async () => {
    await open();
    fireEvent.change(screen.getByLabelText("Name"), { target: { value: "Banco" } });
    me.mockResolvedValue(null);

    await anotherTabReplacesTheSession();

    expect(screen.getByLabelText("Name")).toHaveValue("Banco");
    expect(screen.getByTestId("moved-session-notice")).toBeInTheDocument();
    expect(replace).not.toHaveBeenCalled();
    expect(hardNavigate).not.toHaveBeenCalled();

    fireEvent.click(screen.getByTestId("moved-session-notice__reload"));
    expect(hardNavigate).toHaveBeenCalledWith("/backoffice/banks/new", expect.any(Function));
  });

  it("goes to sign in at the next chance once there is nothing left to lose", async () => {
    await open();
    const name = screen.getByLabelText("Name");
    fireEvent.change(name, { target: { value: "Banco" } });
    me.mockResolvedValue(null);
    await anotherTabReplacesTheSession();

    fireEvent.change(name, { target: { value: "" } });
    await act(async () => void globalThis.dispatchEvent(new Event("focus")));

    await waitFor(() => expect(replace).toHaveBeenCalledWith(expect.stringMatching(/^\/login\?/)));
  });

  it.each([
    ["the same person", IN_NORTH],
    ["somebody else", { ...IN_NORTH, id: "0190a001-0000-7000-8000-0000000000ff" }],
  ])("is whole again for %s who signs in without another document", async (_who, identity) => {
    const subscribe = vi
      .spyOn(mercureSubscriber, "subscribe")
      .mockImplementation(() => ({ close: vi.fn() }));
    await open();
    const name = screen.getByLabelText("Name");
    fireEvent.change(name, { target: { value: "Banco" } });
    me.mockResolvedValue(null);
    await anotherTabReplacesTheSession();
    expect(isMoveHeld()).toBe(true);
    fireEvent.change(name, { target: { value: "" } });
    await act(async () => void globalThis.dispatchEvent(new Event("focus")));
    subscribe.mockClear();

    me.mockResolvedValue(identity);
    await act(async () => fireEvent.click(screen.getByRole("button", { name: "sign in" })));

    fireEvent.change(await screen.findByLabelText("Name"), { target: { value: "Otro" } });
    expect(screen.queryByTestId("moved-session-notice")).toBeNull();
    await waitFor(() => expect(subscribe).toHaveBeenCalledTimes(1));

    // It follows what other tabs do again, too.
    const asked = me.mock.calls.length;
    localStorage.setItem("erpify:credential-replaced", String(Date.now() + 1));
    await act(async () => void globalThis.dispatchEvent(new Event("storage")));
    expect(me.mock.calls.length).toBeGreaterThan(asked);
    subscribe.mockRestore();
  });

  it.each([
    ["ended", null],
    ["is in another organization", sessionIn(memberOf(["Norte", "Sur"], 1)).user],
  ])("knows that its session %s while it shows a credential once", async (_what, identity) => {
    await open();
    holdCredentialReplacementReload();
    me.mockResolvedValue(identity);

    await anotherTabReplacesTheSession();

    await waitFor(() => expect(isSessionGone()).toBe(true));
    expect(isMoveHeld()).toBe(false);
    expect(screen.getByLabelText("Name")).toBeInTheDocument();
  });

  it("goes to sign in when all it holds is a password", async () => {
    await open(
      <CurrentPasswordDialog
        open
        onOpenChange={vi.fn()}
        title="Prove it"
        description="Your password"
        confirmLabel="Confirm"
        testIdPrefix="proof"
        onConfirm={vi.fn()}
      />,
    );
    fireEvent.change(screen.getByTestId("proof__password"), { target: { value: "secret" } });
    me.mockResolvedValue(null);

    await anotherTabReplacesTheSession();

    expect(screen.queryByTestId("proof__password")).toBeNull();
    expect(replace).toHaveBeenCalledWith(expect.stringMatching(/^\/login\?/));
  });

  it("goes to sign in at once with nothing typed", async () => {
    await open();
    me.mockResolvedValue(null);

    await anotherTabReplacesTheSession();

    await waitFor(() =>
      expect(replace).toHaveBeenCalledWith(expect.stringMatching(/^\/login\?/)),
    );
    expect(screen.queryByLabelText("Name")).toBeNull();
  });
});

it("leaves the query behind when its session was in another organization before it ended", async () => {
  globalThis.history.replaceState(null, "", "/backoffice/banks/new?after=0190");
  await open();
  const name = screen.getByLabelText("Name");
  fireEvent.change(name, { target: { value: "Banco" } });
  me.mockResolvedValue(sessionIn(memberOf(["Norte", "Sur"], 1)).user);
  await anotherTabReplacesTheSession();
  // Not the marker: what the page was told by the server is enough.
  localStorage.setItem("erpify:credential-replaced", "null");
  fireEvent.change(name, { target: { value: "" } });
  me.mockResolvedValue(null);
  await act(async () => fireEvent.click(screen.getByRole("button", { name: "sign in" })));

  expect(replace).toHaveBeenCalledWith(
    `/login?next=${encodeURIComponent("/backoffice/banks/new")}`,
  );
});

describe("the page that asked for a switch nobody answered", () => {
  it("says why to sign in, and leaves the query behind, however late the network returns", async () => {
    globalThis.history.replaceState(null, "", "/backoffice/banks/new?after=0190");
    await open();
    post.mockRejectedValueOnce(offline());
    me.mockRejectedValueOnce(new Error("offline"));
    await act(async () => fireEvent.click(screen.getByRole("button", { name: "switch" })));

    vi.useFakeTimers({ toFake: ["Date"], now: Date.now() + 10 * 60_000 });
    try {
      me.mockResolvedValue(null);
      await act(async () => void globalThis.dispatchEvent(new Event("online")));
    } finally {
      vi.useRealTimers();
    }

    expect(replace).toHaveBeenCalledWith(
      `/login?next=${encodeURIComponent("/backoffice/banks/new")}&reason=access-unconfirmed`,
    );
  });

  it("asks who it is again when the network returns, until it is told", async () => {
    await open();
    post.mockRejectedValueOnce(offline());
    me.mockRejectedValueOnce(new Error("offline"));
    await act(async () => fireEvent.click(screen.getByRole("button", { name: "switch" })));
    expect(me).toHaveBeenCalledTimes(2);

    me.mockResolvedValue(sessionIn(memberOf(["Norte", "Sur"], 1)).user);
    await act(async () => void globalThis.dispatchEvent(new Event("online")));

    expect(me).toHaveBeenCalledTimes(3);
    expect(hardNavigate).toHaveBeenCalledTimes(1);
  });
});
