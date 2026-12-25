import type { ReactNode } from "react";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { act, fireEvent, screen } from "@testing-library/react";
import { renderWithIntl } from "../_intl";
import { LoginOutcomeKind, type LoginOutcome } from "@/context/backoffice/user/domain/LoginOutcome";
import { Locale } from "@/context/shared/i18n/domain/Locale";
import {
  claimDeparture,
  DepartureReason,
  releaseDeparture,
} from "@/context/shared/navigation/application/departure";

const router = { push: vi.fn(), replace: vi.fn(), refresh: vi.fn() };
vi.mock("next/navigation", () => ({
  useRouter: () => router,
  useSearchParams: () => new URLSearchParams(),
  usePathname: () => "/",
}));

vi.mock("@/context/shared/access/application/useSession", () => ({
  useSession: () => ({ login: vi.fn(), refresh: vi.fn(), status: "unauthenticated" }),
}));

vi.mock("@/context/shared/connectivity/infrastructure/useOnlineStatus", () => ({
  useOnlineStatus: () => true,
}));

let outcome: LoginOutcome;
vi.mock("@/context/shared/dependency-injection/infrastructure/Container", () => ({
  container: { get: () => ({ login: async () => outcome, run: () => new Promise(() => {}) }) },
}));

vi.mock("@/context/shared/notification/infrastructure/Toast", () => ({
  toastNotifier: { success: vi.fn(), error: vi.fn(), dismissAll: vi.fn() },
}));

// The shell's own behaviour is its own suite's subject; what is read here is where its language is declared.
vi.mock("@/app/backoffice/BackOfficeLayoutClient", () => ({
  default: ({ children }: { children: ReactNode }) => (
    <main>
      <h1>Shell</h1>
      {children}
    </main>
  ),
}));

import AcceptInvitationPage from "@/app/(auth)/accept-invitation/page";
import ForgotPasswordPage from "@/app/(auth)/forgot-password/page";
import LoginPage from "@/app/(auth)/login/page";
import RecoveryPage from "@/app/(auth)/recovery/page";
import ResetPasswordPage from "@/app/(auth)/reset-password/page";
import BackOfficeLayout from "@/app/backoffice/layout";
import UsersLayout from "@/app/backoffice/users/layout";
import NotFound from "@/app/not-found";
import LandingPage from "@/app/page";
import StatusPage from "@/app/status/page";
import { SessionExpiryCurtain } from "@/context/shared/access/infrastructure/ui/SessionExpiryCurtain";

/** Renders as the root layout does for a reader whose language is Spanish. */
function renderInSpanish(page: ReactNode): void {
  renderWithIntl(<div lang={Locale.ES}>{page}</div>, Locale.ES);
}

/** The language a reader is told `element` is in: the nearest declaration above it. */
function languageOf(element: Element): string | null {
  return element.closest("[lang]")?.getAttribute("lang") ?? null;
}

function signIn(): void {
  fireEvent.change(screen.getByTestId("login-form__email"), { target: { value: "a@b.com" } });
  fireEvent.change(screen.getByTestId("login-form__password"), { target: { value: "secret123" } });
  fireEvent.click(screen.getByTestId("login-form__submit"));
}

beforeEach(() => {
  releaseDeparture();
  outcome = { kind: LoginOutcomeKind.INVALID_CREDENTIALS };
});

describe("a surface no catalogue holds, in a Spanish document", () => {
  it.each([
    ["the landing page", <LandingPage key="page" />],
    ["the status page", <StatusPage key="page" />],
    ["the forgotten-password page", <ForgotPasswordPage key="page" />],
    ["the password-reset page", <ResetPasswordPage key="page" />],
    ["the recovery page", <RecoveryPage key="page" />],
    ["the invitation page", <AcceptInvitationPage key="page" />],
  ])("declares %s English", (_case, page) => {
    renderInSpanish(page);

    for (const heading of screen.getAllByRole("heading", { level: 1 })) {
      expect(languageOf(heading)).toBe("en");
    }
  });

  it("declares the session-expiry curtain English, whatever it replaced", () => {
    renderInSpanish(
      <SessionExpiryCurtain>
        <p>Contenido</p>
      </SessionExpiryCurtain>,
    );
    expect(languageOf(screen.getByText("Contenido"))).toBe("es");

    act(() => {
      claimDeparture(DepartureReason.SESSION_EXPIRED);
    });

    expect(languageOf(screen.getByTestId("session-expiry__heading"))).toBe("en");
    expect(languageOf(screen.getByTestId("session-expiry__sign-in"))).toBe("en");
  });
});

describe("a surface the catalogues hold, in a Spanish document", () => {
  it("lets an error screen speak the language of the document", () => {
    renderInSpanish(<NotFound />);

    const heading = screen.getByRole("heading", { level: 1, name: "Página no encontrada" });
    expect(languageOf(heading)).toBe("es");
    expect(screen.getByText("Volver al inicio")).toBeInTheDocument();
  });

  it("lets the back-office shell do so, and leaves each English page inside it to declare itself", () => {
    renderInSpanish(
      <BackOfficeLayout>
        <UsersLayout>
          <h2>Users</h2>
        </UsersLayout>
      </BackOfficeLayout>,
    );

    expect(languageOf(screen.getByRole("heading", { level: 1 }))).toBe("es");
    expect(languageOf(screen.getByRole("heading", { level: 2 }))).toBe("en");
  });
});

describe("the sign-in screen in a Spanish document", () => {
  it("speaks Spanish, and declares the shared English pieces inside it English", async () => {
    renderInSpanish(<LoginPage />);

    expect(languageOf(screen.getByRole("heading", { level: 1 }))).toBe("es");
    expect(languageOf(screen.getByTestId("login-form__submit"))).toBe("es");
    expect(languageOf(screen.getByText("Contraseña"))).toBe("es");
    expect(languageOf(screen.getByTestId("login-form__password-toggle"))).toBe("en");
    for (const suffix of screen.getAllByText("(required)")) expect(languageOf(suffix)).toBe("en");

    signIn();
    expect(languageOf(await screen.findByTestId("login-form__error"))).toBe("es");
  });

  it("keeps the second step's own words apart from the ones the form hands it", async () => {
    outcome = { kind: LoginOutcomeKind.SECOND_FACTOR_REQUIRED };
    renderInSpanish(<LoginPage />);
    signIn();

    const code = await screen.findByTestId("login-form__code");
    expect(languageOf(code)).toBe("en");
    expect(languageOf(screen.getByText("Authentication code"))).toBe("en");
    expect(languageOf(screen.getByRole("heading", { level: 1 }))).toBe("en");
    expect(languageOf(screen.getByText(/^Tu cuenta usa/))).toBe("es");
    expect(languageOf(screen.getByTestId("login-form__code-submit"))).toBe("es");
    expect(languageOf(screen.getByTestId("login-form__code-cancel"))).toBe("es");

    fireEvent.change(code, { target: { value: "123456" } });
    outcome = { kind: LoginOutcomeKind.INVALID_CREDENTIALS };
    fireEvent.click(screen.getByTestId("login-form__code-submit"));
    expect(languageOf(await screen.findByTestId("login-form__code-refused"))).toBe("en");
  });

  it.each([
    ["login-form__code-rate-limited", LoginOutcomeKind.RATE_LIMITED],
    ["login-form__second-step-error", LoginOutcomeKind.REQUEST_FAILED],
  ] as const)("declares the second step's %s notice English", async (testId, kind) => {
    outcome = { kind: LoginOutcomeKind.SECOND_FACTOR_REQUIRED };
    renderInSpanish(<LoginPage />);
    signIn();

    fireEvent.change(await screen.findByTestId("login-form__code"), {
      target: { value: "123456" },
    });
    outcome = { kind };
    fireEvent.click(screen.getByTestId("login-form__code-submit"));

    expect(languageOf(await screen.findByTestId(testId))).toBe("en");
  });

  it("declares the access wall English, and its way back returns to the Spanish form", async () => {
    outcome = { kind: LoginOutcomeKind.SUSPENDED };
    renderInSpanish(<LoginPage />);
    signIn();

    expect(languageOf(await screen.findByTestId("access-wall--suspended"))).toBe("en");
    fireEvent.click(screen.getByTestId("access-wall__sign-in--suspended"));
    expect(languageOf(screen.getByRole("heading", { level: 1 }))).toBe("es");
  });
});
