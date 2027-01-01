import { describe, it, expect, beforeEach, vi } from "vitest";
import { act, fireEvent, screen, waitFor, within } from "@testing-library/react";

const { push, nav, auth } = vi.hoisted(() => ({
  push: vi.fn(),
  nav: { pathname: "/backoffice" },
  auth: { session: null as Session | null, status: "authenticated" as string },
}));

vi.mock("@/context/shared/access/application/useSession", () => ({
  useSession: () => ({ ...auth, login: vi.fn(), logout: vi.fn(), override: vi.fn() }),
}));

vi.mock("@/context/shared/access/application/useRecoveryReadiness", () => ({
  useRecoveryReadiness: () => ({ readiness: { kind: "unknown" }, publish: vi.fn() }),
  useRecoveryReadinessPublisher: () => vi.fn(),
}));
vi.mock("@/context/shared/access/infrastructure/ui/RecoveryReadinessProvider", () => ({
  RecoveryReadinessProvider: ({ children }: { children: React.ReactNode }) => children,
}));

vi.mock("next/navigation", () => {
  const router = { push, replace: vi.fn(), refresh: vi.fn(), back: vi.fn(), prefetch: vi.fn() };
  return { useRouter: () => router, usePathname: () => nav.pathname };
});

import BackOfficeLayoutClient from "@/app/backoffice/BackOfficeLayoutClient";
import { Routes } from "@/context/shared/routing/domain/Routes";
import { AccessContext } from "@/context/shared/access/domain/AccessContext";
import { Permission } from "@/context/shared/access/domain/Permission";
import { UserStatus } from "@/context/shared/access/domain/UserStatus";
import type { Session } from "@/context/shared/access/domain/Session";
import { releaseDeparture } from "@/context/shared/navigation/application/departure";
import { Locale } from "@/context/shared/i18n/domain/Locale";
import { renderWithIntl } from "../../_intl";

const SESSION: Session = {
  user: {
    id: "0190aaaa-bbbb-7ccc-8ddd-0e1f2a3b4c5d",
    email: "ada@erpify.test",
    status: UserStatus.ACTIVE,
    roles: ["ADMIN"],
    permissions: [Permission.USERS_READ],
  },
  roles: ["ADMIN"],
  permissions: [Permission.USERS_READ],
  context: AccessContext.BACKOFFICE,
};

const BANK_DETAIL = `${Routes.BACKOFFICE}/banks/0190aaaa-bbbb-7ccc-8ddd-0e1f2a3b4c5d`;

function renderLayout(locale: Locale = Locale.EN) {
  return renderWithIntl(
    <BackOfficeLayoutClient>
      <p>Section content</p>
    </BackOfficeLayoutClient>,
    locale,
  );
}

function sidebar(): HTMLElement {
  return screen.getByTestId("bo-layout__sidebar");
}

describe("BackOfficeLayoutClient wayfinding", () => {
  beforeEach(() => {
    vi.clearAllMocks();
    globalThis.localStorage.clear();
    nav.pathname = Routes.BACKOFFICE;
    auth.session = SESSION;
    auth.status = "authenticated";
    releaseDeparture();
  });

  it("opens the section holding the route on first render, with its leaf marked current", () => {
    // A deep link or a reload lands straight on the detail page: the section must already be open,
    // or the operator sees a collapsed parent and no trace of where they are.
    nav.pathname = BANK_DETAIL;
    renderLayout();

    const treasury = within(sidebar()).getByRole("button", { name: "Treasury" });
    expect(treasury).toHaveClass("sidebar-item--active");
    expect(treasury).toHaveAttribute("aria-expanded", "true");

    const banks = within(sidebar()).getByRole("link", { name: "Banks" });
    expect(banks).toHaveAttribute("aria-current", "page");
    expect(within(sidebar()).getByRole("link", { name: "Bank Accounts" })).not.toHaveAttribute(
      "aria-current",
    );
  });

  it("marks one entry current when a page's path extends another entry's", () => {
    nav.pathname = `${Routes.BACKOFFICE}/docs/flow`;
    renderLayout();

    const current = within(sidebar())
      .getAllByRole("link")
      .filter((link) => link.getAttribute("aria-current") === "page")
      .map((link) => link.textContent);
    expect(current).toEqual(["How ERPify Works"]);
  });

  it("speaks Spanish to a Spanish reader, from the menu to the controls of the top bar", () => {
    nav.pathname = `${Routes.BACKOFFICE}/banks`;
    renderLayout(Locale.ES);

    const menu = within(sidebar());
    expect(menu.getByRole("button", { name: "Tesorería" })).toHaveAttribute(
      "aria-expanded",
      "true",
    );
    expect(menu.getByRole("link", { name: "Bancos" })).toHaveAttribute("aria-current", "page");
    expect(screen.getByRole("link", { name: "Saltar al contenido principal" })).toBeVisible();
    expect(screen.getByTestId("bo-layout__topbar-title")).toHaveTextContent("Bancos");
    expect(screen.getByTestId("bo-layout__topbar-toggle")).toHaveAccessibleName(
      "Contraer la barra lateral",
    );
    expect(screen.getByTestId("bo-layout__topbar-search")).toHaveAccessibleName("Ir a una página");
    expect(screen.getByTestId("bo-layout__topbar-account")).toHaveAccessibleName(
      "Menú de la cuenta",
    );
    expect(sidebar().textContent).not.toMatch(/Treasury|Banks|Account|Settings|coming soon/);
  });

  it("gives the whole section title to a pointer when the top bar cuts it", () => {
    nav.pathname = `${Routes.BACKOFFICE}/banks`;
    renderLayout(Locale.ES);
    expect(screen.getByTestId("bo-layout__topbar-title")).toHaveAttribute("title", "Bancos");
  });

  it("states the collapsed state of a section it does not hold", () => {
    renderLayout();

    const sales = within(sidebar()).getByRole("button", { name: /^Sales/ });
    expect(sales).toHaveAttribute("aria-expanded", "false");

    fireEvent.click(sales);

    expect(sales).toHaveAttribute("aria-expanded", "true");
    expect(sales).toHaveAttribute("aria-controls");
  });

  it("marks entries whose module is not built yet, and leaves live ones unmarked", () => {
    renderLayout();

    expect(within(sidebar()).getByRole("link", { name: "Invoicing, coming soon" })).toHaveAttribute(
      "title",
      "Invoicing (coming soon)",
    );
    expect(within(sidebar()).getByRole("button", { name: "Treasury" })).toHaveAttribute(
      "title",
      "Treasury",
    );
  });

  it("lights the same leaf in the mobile drawer", async () => {
    nav.pathname = BANK_DETAIL;
    renderLayout();

    fireEvent.click(screen.getByLabelText("Open navigation menu"));
    const drawer = await screen.findByRole("dialog", { name: "Navigation menu" });

    expect(within(drawer).getByRole("link", { name: "Banks" })).toHaveAttribute(
      "aria-current",
      "page",
    );
    expect(
      within(drawer).getByRole("link", { name: "Invoicing, coming soon" }),
    ).toBeInTheDocument();
  });

  it("marks the parent current in the drawer when its leaves are not listed there", async () => {
    nav.pathname = `${Routes.BACKOFFICE}/quotes`;
    renderLayout();

    fireEvent.click(screen.getByLabelText("Open navigation menu"));
    const drawer = await screen.findByRole("dialog", { name: "Navigation menu" });

    const current = within(drawer)
      .getAllByRole("link")
      .filter((link) => link.getAttribute("aria-current") === "page");
    expect(current).toEqual([within(drawer).getByRole("link", { name: "Sales, coming soon" })]);
  });

  it("keeps the drawer short by not listing the leaves of a parent that is entirely planned", async () => {
    renderLayout();

    fireEvent.click(screen.getByLabelText("Open navigation menu"));
    const drawer = await screen.findByRole("dialog", { name: "Navigation menu" });

    expect(
      within(drawer).getByRole("link", { name: "Customers, coming soon" }),
    ).toBeInTheDocument();
    expect(within(drawer).queryByRole("link", { name: /^Clients/ })).toBeNull();
    // A parent with one live leaf still lists all of them, planned ones included.
    expect(within(drawer).getByRole("link", { name: "Banks" })).toBeInTheDocument();
    expect(
      within(drawer).getByRole("link", { name: "Cash Flow, coming soon" }),
    ).toBeInTheDocument();
  });
});

describe("BackOfficeLayoutClient go-to palette", () => {
  beforeEach(() => {
    vi.clearAllMocks();
    globalThis.localStorage.clear();
    nav.pathname = Routes.BACKOFFICE;
    auth.session = SESSION;
    auth.status = "authenticated";
    releaseDeparture();
  });

  async function openWithShortcut(): Promise<HTMLElement> {
    fireEvent.keyDown(document.body, { key: "k", ctrlKey: true });
    return screen.findByRole("combobox", { name: "Go to page" });
  }

  it("opens on Ctrl/Cmd+K with the focus in the field, and ignores the bare letter", async () => {
    renderLayout();

    fireEvent.keyDown(document.body, { key: "k" });
    expect(screen.queryByTestId("go-to-palette")).toBeNull();

    const input = await openWithShortcut();
    await vi.waitFor(() => expect(input).toHaveFocus());
  });

  it("opens from the top-bar control, which no longer pretends to be a dead search button", async () => {
    renderLayout();

    fireEvent.click(screen.getByTestId("bo-layout__topbar-search"));

    expect(await screen.findByRole("combobox", { name: "Go to page" })).toBeInTheDocument();
  });

  it("filters, moves with the arrow keys and opens the active page on Enter", async () => {
    renderLayout();
    const input = await openWithShortcut();

    fireEvent.change(input, { target: { value: "bank" } });
    const options = screen.getAllByRole("option");
    expect(options[0]).toHaveAttribute("aria-selected", "true");
    expect(input).toHaveAttribute("aria-activedescendant", options[0].id);

    fireEvent.keyDown(input, { key: "ArrowDown" });
    expect(screen.getAllByRole("option")[1]).toHaveAttribute("aria-selected", "true");

    fireEvent.keyDown(input, { key: "Enter" });

    expect(push).toHaveBeenCalledWith(`${Routes.BACKOFFICE}/bank-accounts`);
    await vi.waitFor(() => expect(screen.queryByTestId("go-to-palette")).toBeNull());
  });

  it("starts afresh each time it opens, and gives the focus back to whoever opened it", async () => {
    renderLayout();
    const opener = screen.getByTestId("bo-layout__topbar-search");
    act(() => opener.focus());
    fireEvent.click(opener);
    fireEvent.change(await screen.findByTestId("go-to-palette__input"), {
      target: { value: "bank" },
    });
    fireEvent.keyDown(screen.getByTestId("go-to-palette__input"), { key: "Enter" });
    await waitFor(() => expect(screen.queryByTestId("go-to-palette")).toBeNull());

    act(() => opener.focus());
    fireEvent.click(opener);
    expect(await screen.findByTestId("go-to-palette__input")).toHaveValue("");

    fireEvent.keyDown(screen.getByTestId("go-to-palette__input"), { key: "Escape" });
    await waitFor(() => expect(screen.queryByTestId("go-to-palette")).toBeNull());
    await waitFor(() => expect(opener).toHaveFocus());
  });

  it("leaves Escape to whoever is still composing a character", async () => {
    renderLayout();
    fireEvent.click(screen.getByTestId("bo-layout__topbar-search"));
    const input = await screen.findByTestId("go-to-palette__input");

    fireEvent.keyDown(input, { key: "Escape", isComposing: true });
    expect(screen.getByTestId("go-to-palette")).toBeInTheDocument();

    fireEvent.keyDown(input, { key: "Escape" });
    await waitFor(() => expect(screen.queryByTestId("go-to-palette")).toBeNull());
  });

  // Safari says that the composition ended before it sends the Enter that ended it, and marks it only with this code.
  it.each([
    ["while it lasts", { isComposing: true }],
    ["in Safari", { keyCode: 229 }],
  ])("leaves Enter to whoever is still composing a character: %s", async (_, composing) => {
    renderLayout();
    fireEvent.click(screen.getByTestId("bo-layout__topbar-search"));
    const input = await screen.findByTestId("go-to-palette__input");

    fireEvent.keyDown(input, { key: "Enter", ...composing });

    expect(push).not.toHaveBeenCalled();
    expect(screen.getByTestId("go-to-palette")).toBeInTheDocument();
  });

  it("offers planned modules as coming soon rather than hiding them", async () => {
    renderLayout();
    const input = await openWithShortcut();

    fireEvent.change(input, { target: { value: "invoicing" } });

    expect(screen.getByRole("option", { name: /Invoicing, coming soon/ })).toBeInTheDocument();
  });

  it("says so when nothing matches", async () => {
    renderLayout();
    const input = await openWithShortcut();

    fireEvent.change(input, { target: { value: "zzz-nothing" } });

    expect(screen.queryAllByRole("option")).toHaveLength(0);
    expect(screen.getByTestId("go-to-palette__empty")).toHaveTextContent("No page matches");
    expect(input).not.toHaveAttribute("aria-activedescendant");
  });

  it("tells a screen reader how many pages match, and when none does", async () => {
    renderLayout();
    const input = await openWithShortcut();
    const status = screen.getByTestId("go-to-palette__status");

    expect(screen.getAllByRole("status")).toContain(status);
    expect(status).toHaveAttribute("aria-live", "polite");
    expect(status).toBeEmptyDOMElement();

    fireEvent.change(input, { target: { value: "banks" } });
    expect(status).toHaveTextContent("1 page found.");

    fireEvent.change(input, { target: { value: "bank" } });
    expect(status).toHaveTextContent(`${screen.getAllByRole("option").length} pages found.`);

    fireEvent.change(input, { target: { value: "zzz-nothing" } });
    expect(status).toHaveTextContent("No page matches “zzz-nothing”.");
  });

  it("does not open on top of another dialog", async () => {
    renderLayout();
    fireEvent.click(screen.getByLabelText("Open navigation menu"));
    await screen.findByRole("dialog", { name: "Navigation menu" });

    fireEvent.keyDown(document.body, { key: "k", ctrlKey: true });

    expect(screen.queryByTestId("go-to-palette")).toBeNull();
  });

  it("never offers a page the session's sidebar hides", async () => {
    auth.session = { ...SESSION, permissions: [], user: { ...SESSION.user, permissions: [] } };
    renderLayout();
    const input = await openWithShortcut();

    fireEvent.change(input, { target: { value: "users" } });

    expect(screen.queryByRole("option", { name: /^Users/ })).toBeNull();
  });
});

describe("BackOfficeLayoutClient top-bar notifications", () => {
  beforeEach(() => {
    vi.clearAllMocks();
    nav.pathname = Routes.BACKOFFICE;
    auth.session = SESSION;
    auth.status = "authenticated";
    releaseDeparture();
  });

  it("leads to the notifications page and claims no unread state it does not have", () => {
    renderLayout();
    const bell = screen.getByTestId("bo-layout__topbar-notifications");

    // The control used to wear a permanent "unread" dot with no notification behind it.
    expect(bell.querySelector(".bo-layout__topbar-badge")).toBeNull();

    fireEvent.click(bell);

    expect(push).toHaveBeenCalledWith(`${Routes.PROFILE}/notifications`);
  });
});
