import { act, fireEvent, screen, waitFor } from "@testing-library/react";
import { useState } from "react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { renderWithIntl } from "../../../_intl";
import { memberOf, sessionIn } from "../../../app/_organizations";

/** The real provider, guard, adapter and hold together: which of them lets go of a page is what is asked here. */
const { me, post, hardNavigate, replace } = vi.hoisted(() => ({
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
    container: { get: (key: string) => (key === "IdentityRepository" ? { me } : sessions) },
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

import { MovedSessionNotice } from "@/app/backoffice/_components/MovedSessionNotice";
import { useOrganizationSwitch } from "@/context/shared/access/application/useOrganizationSwitch";
import { AuthProvider } from "@/context/shared/access/infrastructure/ui/AuthProvider";
import { RequireAuth } from "@/context/shared/access/infrastructure/ui/RequireAuth";
import { HttpError } from "@/context/shared/http-client/domain/HttpError";
import { forgetSessionTag } from "@/context/shared/http-client/infrastructure/sessionTag";
import { releaseDeparture } from "@/context/shared/navigation/application/departure";
import { forgetHeldMove } from "@/context/shared/navigation/application/heldMove";
import { useUnsavedWork } from "@/context/shared/navigation/application/useUnsavedWork";
import { resetCredentialReplacementForTests } from "@/context/shared/navigation/infrastructure/credentialReplacement";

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

async function open(): Promise<void> {
  me.mockResolvedValueOnce(IN_NORTH);
  renderWithIntl(
    <AuthProvider>
      <RequireAuth>
        <Page />
      </RequireAuth>
    </AuthProvider>,
  );
  await screen.findByLabelText("Name");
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
  forgetHeldMove();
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

  it("goes to sign in at once with nothing typed", async () => {
    await open();
    me.mockResolvedValue(null);

    await anotherTabReplacesTheSession();

    expect(screen.queryByLabelText("Name")).toBeNull();
    expect(replace).toHaveBeenCalledWith(expect.stringMatching(/^\/login\?/));
  });
});

describe("the page that asked for a switch nobody answered", () => {
  it("asks who it is again when the network returns, until it is told", async () => {
    await open();
    post.mockRejectedValueOnce(
      new HttpError({
        type: "network-error",
        title: "Offline",
        status: 0,
        instance: "0190a001-0000-7000-8000-000000000001",
        "correlation-id": "0190a001-0000-7000-8000-000000000002",
      }),
    );
    me.mockRejectedValueOnce(new Error("offline"));
    await act(async () => fireEvent.click(screen.getByRole("button", { name: "switch" })));
    expect(me).toHaveBeenCalledTimes(2);

    me.mockResolvedValue(sessionIn(memberOf(["Norte", "Sur"], 1)).user);
    await act(async () => void globalThis.dispatchEvent(new Event("online")));

    expect(me).toHaveBeenCalledTimes(3);
    expect(hardNavigate).toHaveBeenCalledTimes(1);
  });
});
