import { describe, expect, it, vi, beforeEach } from "vitest";
import { screen, fireEvent, act } from "@testing-library/react";
import { AuthStatus } from "@/context/shared/access/infrastructure/ui/AuthContext";

let status: AuthStatus = AuthStatus.UNAUTHENTICATED;
const refresh = vi.fn();
vi.mock("@/context/shared/access/application/useSession", () => ({
  useSession: () => ({ status, refresh }),
}));

vi.mock("next/navigation", () => ({ useRouter: () => ({ refresh: vi.fn() }) }));

import { Navbar } from "@/app/_components/Navbar";
import { Footer } from "@/app/_components/Footer";
import { Locale } from "@/context/shared/i18n/domain/Locale";
import { Routes } from "@/context/shared/routing/domain/Routes";
import { renderWithIntl } from "../../_intl";
import { misdeclaredWords } from "../../_spokenLanguage";

/** The brand, and a language named in itself. */
const PROPER_NAMES = ["Erpify", "Español"];

const DESKTOP_SIGN_IN = "navbar__link-login";
const MOBILE_SIGN_IN = "navbar__link-login--mobile";

function renderNavbar(goToBackoffice: () => void = vi.fn()): void {
  renderWithIntl(<Navbar goToBackoffice={goToBackoffice} />);
}

function openMobileMenu(): void {
  fireEvent.click(screen.getByTestId("navbar__mobile-menu-toggle"));
}

beforeEach(() => {
  status = AuthStatus.UNAUTHENTICATED;
  refresh.mockReset();
  refresh.mockResolvedValue(null);
});

describe("Navbar — Sign in follows the session", () => {
  it.each([AuthStatus.AUTHENTICATED, AuthStatus.HYDRATING])(
    "offers no Sign in when the session is %s, on desktop or mobile",
    (current) => {
      status = current;
      renderNavbar();
      openMobileMenu();

      expect(screen.queryByTestId(DESKTOP_SIGN_IN)).toBeNull();
      expect(screen.queryByTestId(MOBILE_SIGN_IN)).toBeNull();
      expect(screen.getByTestId("navbar__go-to-backoffice-button")).toBeTruthy();
      expect(screen.getByTestId("navbar__go-to-backoffice-button--mobile")).toBeTruthy();
    },
  );

  it("offers Sign in to /login when the session is unauthenticated, on desktop and mobile", () => {
    renderNavbar();
    openMobileMenu();

    expect(screen.getByTestId(DESKTOP_SIGN_IN).getAttribute("href")).toBe("/login");
    expect(screen.getByTestId(MOBILE_SIGN_IN).getAttribute("href")).toBe("/login");
    expect(screen.getByTestId("navbar__go-to-backoffice-button")).toBeTruthy();
    expect(screen.getByTestId("navbar__go-to-backoffice-button--mobile")).toBeTruthy();
  });

  it("says whether the mobile menu is open, and which part of the page it is", () => {
    renderNavbar();
    const toggle = screen.getByTestId("navbar__mobile-menu-toggle");
    expect(toggle).toHaveAttribute("aria-expanded", "false");
    expect(toggle).not.toHaveAttribute("aria-controls");

    fireEvent.click(toggle);

    expect(toggle).toHaveAttribute("aria-expanded", "true");
    expect(screen.getByTestId("navbar__link-status--mobile").parentElement).toHaveAttribute(
      "id",
      toggle.getAttribute("aria-controls"),
    );
  });

  it("closes the mobile menu with Escape and gives the focus back to its button", () => {
    renderNavbar();
    openMobileMenu();
    const link = screen.getByTestId("navbar__link-status--mobile");
    link.focus();

    fireEvent.keyDown(link, { key: "Escape" });

    expect(screen.queryByTestId("navbar__link-status--mobile")).toBeNull();
    expect(screen.getByTestId("navbar__mobile-menu-toggle")).toHaveFocus();
  });

  it("gives every link of the footer the height of a finger", () => {
    renderWithIntl(<Footer />);
    const links = screen.getAllByRole("link").filter((link) => link.matches(".footer__link"));
    expect(links).toHaveLength(4);
    for (const link of links) expect(link).toHaveClass("any-pointer-coarse:min-h-11");
  });

  it("gives every link of the mobile menu the height of a finger", () => {
    renderNavbar();
    openMobileMenu();

    for (const link of ["navbar__link-status--mobile", MOBILE_SIGN_IN]) {
      expect(screen.getByTestId(link)).toHaveClass("any-pointer-coarse:min-h-11");
    }
  });

  it("offers neither Sign in nor the Backoffice entry while the session is unavailable, on desktop or mobile", () => {
    status = AuthStatus.UNAVAILABLE;
    renderNavbar();
    openMobileMenu();

    expect(screen.queryByTestId(DESKTOP_SIGN_IN)).toBeNull();
    expect(screen.queryByTestId(MOBILE_SIGN_IN)).toBeNull();
    expect(screen.queryByTestId("navbar__go-to-backoffice-button")).toBeNull();
    expect(screen.queryByTestId("navbar__go-to-backoffice-button--mobile")).toBeNull();
    // The rest of the navbar stays usable: the outage is the session's, not the page's.
    expect(screen.getByTestId("navbar__link-status")).toBeTruthy();
    expect(screen.getByTestId("navbar__link-status--mobile")).toBeTruthy();
  });
});

describe("Navbar — session unavailable notice", () => {
  const CLUSTERS = [
    ["desktop", "navbar__session-unavailable", "navbar__session-unavailable-retry"],
    ["mobile", "navbar__session-unavailable--mobile", "navbar__session-unavailable-retry--mobile"],
  ] as const;

  it.each(CLUSTERS)(
    "tells the visitor sign-in is unavailable, on %s",
    (_cluster, noticeId, retryId) => {
      status = AuthStatus.UNAVAILABLE;
      renderNavbar();
      openMobileMenu();

      const notice = screen.getByTestId(noticeId);
      // Not a live region: it mounts already holding its text, which a region never announces,
      // and it wraps the retry control.
      expect(notice.getAttribute("role")).toBeNull();
      expect(notice.textContent).toContain("Sign-in temporarily unavailable");
      const retry = screen.getByTestId(retryId);
      expect(retry).toHaveAccessibleName("Try again");
      expect(retry.getAttribute("type")).toBe("button");
    },
  );

  it.each(CLUSTERS)(
    "asks the session provider again on this route when Try again is pressed, on %s",
    async (_cluster, _noticeId, retryId) => {
      status = AuthStatus.UNAVAILABLE;
      let settle!: () => void;
      refresh.mockReturnValue(
        new Promise<null>((resolve) => {
          settle = () => resolve(null);
        }),
      );
      renderNavbar();
      openMobileMenu();

      const retry = screen.getByTestId(retryId);
      fireEvent.click(retry);

      expect(refresh).toHaveBeenCalledTimes(1);
      expect((retry as HTMLButtonElement).disabled).toBe(true);
      await act(async () => {
        settle();
      });
      expect((retry as HTMLButtonElement).disabled).toBe(false);
    },
  );

  it.each([AuthStatus.AUTHENTICATED, AuthStatus.UNAUTHENTICATED, AuthStatus.HYDRATING])(
    "shows no notice when the session is %s",
    (current) => {
      status = current;
      renderNavbar();
      openMobileMenu();

      expect(screen.queryByTestId("navbar__session-unavailable")).toBeNull();
      expect(screen.queryByTestId("navbar__session-unavailable--mobile")).toBeNull();
    },
  );
});

describe("Navbar — Backoffice entry", () => {
  it.each([AuthStatus.AUTHENTICATED, AuthStatus.UNAUTHENTICATED, AuthStatus.HYDRATING])(
    "invokes goToBackoffice from both clusters when the session is %s",
    (current) => {
      status = current;
      const goToBackoffice = vi.fn();
      renderNavbar(goToBackoffice);
      openMobileMenu();

      fireEvent.click(screen.getByTestId("navbar__go-to-backoffice-button"));
      fireEvent.click(screen.getByTestId("navbar__go-to-backoffice-button--mobile"));

      expect(goToBackoffice).toHaveBeenCalledTimes(2);
    },
  );
});

describe("Navbar — resolved session status", () => {
  it.each(Object.values(AuthStatus))("exposes %s on the nav root", (current) => {
    status = current;
    renderNavbar();

    expect(screen.getByRole("navigation").getAttribute("data-session-status")).toBe(current);
  });

  it("reserves the desktop Sign in slot while hydrating with an inert placeholder", () => {
    status = AuthStatus.HYDRATING;
    const { container } = renderWithIntl(<Navbar goToBackoffice={vi.fn()} />);

    const placeholder = container.querySelector(".navbar__menu .navbar__link--login");
    expect(placeholder).not.toBeNull();
    expect(placeholder?.tagName).toBe("SPAN");
    expect(placeholder?.getAttribute("aria-hidden")).toBe("true");
    expect(placeholder?.hasAttribute("href")).toBe(false);
    expect(placeholder?.hasAttribute("tabindex")).toBe(false);
    expect(placeholder?.hasAttribute("data-testid")).toBe(false);
    expect(screen.queryByRole("link", { name: "Sign in" })).toBeNull();
  });

  it.each([AuthStatus.AUTHENTICATED, AuthStatus.UNAUTHENTICATED, AuthStatus.UNAVAILABLE])(
    "renders no placeholder once the session is %s",
    (current) => {
      status = current;
      const { container } = renderWithIntl(<Navbar goToBackoffice={vi.fn()} />);

      expect(container.querySelector(".navbar__menu span.navbar__link--login")).toBeNull();
    },
  );
});

describe("the public navigation in Spanish", () => {
  it.each(Object.values(AuthStatus))("speaks it when the session is %s", (current) => {
    status = current;
    renderWithIntl(
      <div lang={Locale.ES}>
        <Navbar goToBackoffice={vi.fn()} />
        <Footer />
      </div>,
      Locale.ES,
    );
    const toggle = screen.getByRole("button", { name: "Abrir el menú de navegación" });
    fireEvent.click(toggle);

    expect(toggle).toHaveAccessibleName("Cerrar el menú de navegación");
    expect(misdeclaredWords(PROPER_NAMES)).toEqual([]);
  });

  it.each([Locale.EN, Locale.ES])("offers the same places in %s", (locale) => {
    renderWithIntl(<Navbar goToBackoffice={vi.fn()} />, locale);
    openMobileMenu();

    for (const suffix of ["", "--mobile"]) {
      expect(screen.getByTestId(`navbar__link-status${suffix}`)).toHaveAttribute(
        "href",
        Routes.STATUS,
      );
      expect(screen.getByTestId(`navbar__link-login${suffix}`)).toHaveAttribute(
        "href",
        Routes.LOGIN,
      );
      expect(screen.getByTestId(`navbar__language${suffix}--es`)).toBeInTheDocument();
      expect(screen.getByTestId(`navbar__language${suffix}--en`)).toBeInTheDocument();
    }
  });
});
