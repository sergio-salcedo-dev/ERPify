import { act, fireEvent, screen, waitFor, within } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

const { auth, revalidate, switchOrganization, hardNavigate, routerReplace, location } = vi.hoisted(
  () => ({
    auth: { session: null as unknown, status: "authenticated" },
    revalidate: vi.fn(() => Promise.resolve(true)),
    switchOrganization: vi.fn(),
    hardNavigate: vi.fn(),
    routerReplace: vi.fn(),
    location: { pathname: "/backoffice/banks" },
  }),
);

vi.mock("@/context/shared/access/application/useSession", () => ({
  useSession: () => ({ ...auth, login: vi.fn(), logout: vi.fn(), override: vi.fn(), revalidate }),
}));
vi.mock("@/context/shared/access/application/useRecoveryReadiness", () => ({
  useRecoveryReadiness: () => ({ readiness: { kind: "unknown" }, publish: vi.fn() }),
  useRecoveryReadinessPublisher: () => vi.fn(),
}));
vi.mock("@/context/shared/access/infrastructure/ui/RecoveryReadinessProvider", () => ({
  RecoveryReadinessProvider: ({ children }: { children: React.ReactNode }) => children,
}));
vi.mock("next/navigation", () => {
  const router = { push: vi.fn(), replace: routerReplace, refresh: vi.fn(), prefetch: vi.fn() };
  return { useRouter: () => router, usePathname: () => location.pathname };
});
vi.mock("@/context/shared/navigation/infrastructure/hardNavigate", () => ({ hardNavigate }));
vi.mock("@/context/shared/dependency-injection/infrastructure/Container", async (original) => {
  const actual =
    await original<
      typeof import("@/context/shared/dependency-injection/infrastructure/Container")
    >();
  return {
    container: {
      get: (name: string) =>
        name === "SessionsRepository" ? { switchOrganization } : actual.container.get(name),
    },
  };
});

import BackOfficeLayoutClient from "@/app/backoffice/BackOfficeLayoutClient";
import { Locale } from "@/context/shared/i18n/domain/Locale";
import { HttpError } from "@/context/shared/http-client/domain/HttpError";
import { releaseDeparture } from "@/context/shared/navigation/application/departure";
import { forgetHeldMove, holdMove } from "@/context/shared/navigation/application/heldMove";
import { registerUnsavedWork } from "@/context/shared/navigation/application/unsavedWork";
import { resetCredentialReplacementForTests } from "@/context/shared/navigation/infrastructure/credentialReplacement";
import { renderWithIntl } from "../../_intl";
import { memberOf, sessionIn } from "../_organizations";

const LONG = `Construcciones y Pavimentos Industriales ${"del Noroeste ".repeat(8)}S. A.`;
const TOPBAR = "organization-control__topbar";
const cleanups: Array<() => void> = [];

function renderShell(names: readonly string[], locale: Locale = Locale.EN) {
  auth.session = sessionIn(memberOf(names));
  return renderWithIntl(
    <BackOfficeLayoutClient>
      <p>Section content</p>
    </BackOfficeLayoutClient>,
    locale,
  );
}

async function openList(): Promise<HTMLElement> {
  fireEvent.click(screen.getByTestId(TOPBAR));
  return screen.findByRole("dialog");
}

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
  localStorage.clear();
  resetCredentialReplacementForTests();
  vi.clearAllMocks();
  switchOrganization.mockReset().mockResolvedValue(undefined);
  hardNavigate.mockReset();
  auth.status = "authenticated";
  location.pathname = "/backoffice/banks";
});

afterEach(() => {
  forgetHeldMove();
  cleanups.splice(0).forEach((cleanup) => cleanup());
  releaseDeparture();
});

describe("the organization in the back-office shell", () => {
  it("is read, and is no control, to somebody of one organization", () => {
    renderShell([LONG]);

    const shown = screen.getByTestId(TOPBAR);
    expect(shown.tagName).not.toBe("BUTTON");
    expect(shown).toHaveTextContent(`Organization: ${LONG}`);
    expect(screen.queryByRole("button", { name: /Switch organization/ })).toBeNull();
  });

  it("is nothing when the server names none", () => {
    renderShell([]);

    expect(screen.queryByTestId(TOPBAR)).toBeNull();
  });

  it("names itself and what it does to somebody of several", async () => {
    renderShell(["Norte", "Norte 2"]);

    expect(screen.getByTestId(TOPBAR)).toHaveAccessibleName(
      "Organization: Norte Switch organization",
    );
    const dialog = await openList();
    const list = within(dialog).getByRole("list", { name: "Your organizations" });

    // The one in use is said in words, and is no button.
    expect(within(list).getAllByRole("listitem")).toHaveLength(2);
    expect(within(list).getByText("You are here")).toBeVisible();
    expect(
      within(list)
        .getAllByRole("button")
        .map((button) => button.textContent),
    ).toEqual(["Norte 2"]);
  });

  it("speaks Spanish to somebody who reads Spanish", async () => {
    renderShell(["Norte", "Sur"], Locale.ES);

    expect(screen.getByTestId(TOPBAR)).toHaveAccessibleName(
      "Organización: Norte Cambiar de organización",
    );
    expect(await openList()).toHaveAccessibleName("Cambiar de organización");
  });

  it("finds one of fifty without its accents or capitals, and says how many are left", async () => {
    renderShell([
      ...Array.from({ length: 49 }, (_, n) => `Delegación ${n + 1}`),
      "Pavimentos Ártabros",
    ]);
    const dialog = await openList();

    fireEvent.change(within(dialog).getByRole("textbox", { name: "Filter organizations" }), {
      target: { value: "artabros" },
    });

    expect(within(dialog).getAllByRole("listitem")).toHaveLength(1);
    expect(within(dialog).getByRole("status")).toHaveTextContent("1 organization found.");

    fireEvent.change(within(dialog).getByRole("textbox"), { target: { value: "zzz" } });
    expect(within(dialog).getByRole("status")).toHaveTextContent("No organization matches “zzz”.");
  });

  it("lists them by name, whatever order they were joined in", async () => {
    renderShell(["Norte", "Zaragoza 10", "Zaragoza 2", "Ávila"]);

    expect(
      within(await openList())
        .getAllByRole("listitem")
        .map((item) => item.textContent),
    ).toEqual(["Ávila", "NorteYou are here", "Zaragoza 2", "Zaragoza 10"]);
  });

  it("offers no filter over a list that is read at a glance", async () => {
    renderShell(["Norte", "Sur"]);

    expect(within(await openList()).queryByRole("textbox")).toBeNull();
  });
});

describe("switching from the shell", () => {
  it("says where it is going, cannot be closed or pressed again, and loads the start page", async () => {
    let agree!: () => void;
    switchOrganization.mockReturnValue(new Promise<void>((resolve) => (agree = resolve)));
    renderShell(["Norte", "Sur", "Este"]);
    const dialog = await openList();

    fireEvent.click(within(dialog).getByRole("button", { name: "Sur" }));
    expect(within(dialog).getByRole("status")).toHaveTextContent("Opening Sur…");
    fireEvent.click(within(dialog).getByRole("button", { name: "Este" }));
    fireEvent.keyDown(dialog, { key: "Escape" });

    expect(screen.getByRole("dialog")).toBeInTheDocument();
    expect(switchOrganization).toHaveBeenCalledTimes(1);
    expect(switchOrganization.mock.calls[0]?.[0]).toMatchObject({ organizationName: "Sur" });

    await act(async () => agree());
    expect(hardNavigate).toHaveBeenCalledWith("/backoffice", expect.any(Function));
    expect(screen.getByRole("dialog")).toBeInTheDocument();
  });

  it("leaves the page as it was after a refusal, and puts the reader on what happened", async () => {
    switchOrganization.mockRejectedValue(refused(404, "membership-not-found"));
    renderShell(["Norte", "Sur"]);

    fireEvent.click(within(await openList()).getByRole("button", { name: "Sur" }));

    const error = await screen.findByTestId("organization-switch__error");
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
    await waitFor(() => expect(error).toHaveFocus());
    expect(screen.getByText("Section content")).toBeInTheDocument();
    expect(revalidate).toHaveBeenCalledTimes(1);

    fireEvent.click(screen.getByTestId("organization-switch__error__dismiss"));
    expect(screen.queryByTestId("organization-switch__error")).toBeNull();
  });

  it("does not claim it stayed when no answer came", async () => {
    switchOrganization.mockRejectedValue(refused(0, "network-error"));
    renderShell(["Norte", "Sur"]);

    fireEvent.click(within(await openList()).getByRole("button", { name: "Sur" }));

    expect(await screen.findByTestId("organization-switch__error")).toHaveTextContent(
      "The change of organization could not be confirmed",
    );
  });

  it("asks before it discards what was not saved", async () => {
    cleanups.push(registerUnsavedWork(() => true));
    renderShell(["Norte", "Sur"]);

    fireEvent.click(within(await openList()).getByRole("button", { name: "Sur" }));

    const question = await screen.findByRole("dialog", {
      name: "You will lose what you have not saved",
    });
    expect(switchOrganization).not.toHaveBeenCalled();
    const stay = within(question).getByRole("button", { name: "Stay here" });
    expect(stay).toHaveFocus();
    fireEvent.click(stay);
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
    expect(switchOrganization).not.toHaveBeenCalled();

    fireEvent.click(within(await openList()).getByRole("button", { name: "Sur" }));
    const region = within(screen.getByRole("dialog")).getByRole("status");
    expect(region).toBeEmptyDOMElement();
    fireEvent.click(await screen.findByRole("button", { name: "Discard and switch" }));
    await waitFor(() => expect(switchOrganization).toHaveBeenCalledTimes(1));
    // The region that was there is the one that speaks: a new one is not read.
    expect(within(screen.getByRole("dialog")).getByRole("status")).toBe(region);
    expect(region).toHaveTextContent("Opening Sur…");
  });

  it("covers the page of the organization that was left when the new one does not load", async () => {
    hardNavigate.mockImplementationOnce((_url, onStayed) => onStayed("not-committed"));
    renderShell(["Norte", "Sur"]);

    fireEvent.click(within(await openList()).getByRole("button", { name: "Sur" }));

    const stalled = await screen.findByRole("dialog", { name: "You now work in Sur" });
    fireEvent.keyDown(stalled, { key: "Escape" });
    fireEvent.click(within(stalled).getByRole("button", { name: "Load the page" }));
    expect(hardNavigate).toHaveBeenCalledTimes(2);
  });
});

describe("a page kept for what is not saved, after the session moved", () => {
  it("says so in a region that was there before, and does not take the page away", () => {
    renderShell(["Norte", "Sur"]);
    const region = document.querySelector(".moved-session-notice");
    expect(region).toHaveAttribute("aria-live", "assertive");
    expect(region).toBeEmptyDOMElement();

    act(() => holdMove());

    expect(document.querySelector(".moved-session-notice")).toBe(region);
    expect(region).toHaveTextContent("This page is out of date");
    expect(hardNavigate).not.toHaveBeenCalled();
  });

  it("loads the page itself, once, and stays there until the page is gone", () => {
    cleanups.push(registerUnsavedWork(() => true));
    renderShell(["Norte", "Sur"]);
    act(() => holdMove());
    const button = screen.getByRole("button", { name: "Load again" });

    fireEvent.click(button);
    fireEvent.click(button);

    expect(revalidate).not.toHaveBeenCalled();
    expect(hardNavigate).toHaveBeenCalledTimes(1);
    expect(button).toHaveAttribute("aria-busy", "true");
    expect(screen.getByTestId("moved-session-notice")).toBeVisible();

    act(() => hardNavigate.mock.calls[0]?.[1]("not-committed"));
    expect(button).toHaveAttribute("aria-busy", "false");
    fireEvent.click(button);
    expect(hardNavigate).toHaveBeenCalledTimes(2);
  });

  it("is within reach of somebody inside a dialog, who presses nothing by typing on", async () => {
    renderShell(["Norte", "Sur"]);
    const dialog = await openList();
    await waitFor(() => expect(dialog).toContainElement(document.activeElement as HTMLElement));

    act(() => holdMove());

    expect(screen.getByTestId("moved-session-notice")).toHaveFocus();
    expect(screen.getByRole("dialog")).toBeInTheDocument();
    // By role: what a dialog hides from a screen reader has none.
    expect(screen.getByRole("button", { name: "Load again" })).toBeInTheDocument();
  });
});

describe("a choice that is owed", () => {
  it("shows nothing of any organization and asks first, keeping where the person was going", () => {
    auth.session = sessionIn(memberOf(["Norte", "Sur"]), { chooseOrganization: true });
    const { container } = renderWithIntl(
      <BackOfficeLayoutClient>
        <p>Section content</p>
      </BackOfficeLayoutClient>,
    );

    expect(container).toBeEmptyDOMElement();
    expect(routerReplace).toHaveBeenCalledWith(
      `/choose-organization?next=${encodeURIComponent("/backoffice/banks")}`,
    );
  });

  it("is not asked of somebody with one organization to choose", () => {
    auth.session = sessionIn(memberOf(["Norte"]), { chooseOrganization: true });
    renderWithIntl(
      <BackOfficeLayoutClient>
        <p>Section content</p>
      </BackOfficeLayoutClient>,
    );

    expect(screen.getByText("Section content")).toBeInTheDocument();
    expect(routerReplace).not.toHaveBeenCalled();
  });
});
