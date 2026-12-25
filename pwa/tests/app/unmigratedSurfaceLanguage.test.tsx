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
import RoadmapLayout from "@/app/backoffice/roadmap/layout";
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
  ])("declares %s English", (_case, page) => {
    renderInSpanish(page);

    for (const heading of screen.getAllByRole("heading", { level: 1 })) {
      expect(languageOf(heading)).toBe("en");
    }
  });
});

describe("a surface the catalogues hold, in a Spanish document", () => {
  it("lets an error screen speak the language of the document", () => {
    renderInSpanish(<NotFound />);

    const heading = screen.getByRole("heading", { level: 1, name: "Página no encontrada" });
    expect(languageOf(heading)).toBe("es");
    expect(screen.getByText("Volver al inicio")).toBeInTheDocument();
  });

  it.each([
    ["the forgotten-password page", <ForgotPasswordPage key="page" />, "Restablece tu contraseña"],
    ["the password-reset page", <ResetPasswordPage key="page" />, "Este enlace ya no es válido"],
    ["the recovery page", <RecoveryPage key="page" />, "Usa tu secreto de recuperación"],
    ["the invitation page", <AcceptInvitationPage key="page" />, "Este enlace ya no es válido"],
  ])("lets %s speak Spanish", (_case, page, heading) => {
    renderInSpanish(page);

    const title = screen.getByRole("heading", { level: 1 });
    expect(title).toHaveTextContent(heading);
    expect(languageOf(title)).toBe("es");
    expect(document.querySelector('[lang="en"]')).toBeNull();
  });

  it("lets the session-expiry curtain do so, whatever it replaced", () => {
    renderInSpanish(
      <SessionExpiryCurtain>
        <p>Contenido</p>
      </SessionExpiryCurtain>,
    );
    expect(languageOf(screen.getByText("Contenido"))).toBe("es");

    act(() => {
      claimDeparture(DepartureReason.SESSION_EXPIRED);
    });

    expect(languageOf(screen.getByTestId("session-expiry__heading"))).toBe("es");
    const signIn = screen.getByRole("link", { name: "Ir a la pantalla de inicio de sesión" });
    expect(signIn).toHaveAttribute("href", expect.stringMatching(/^\/login/));
  });

  it("lets the back-office shell do so, and leaves each English page inside it to declare itself", () => {
    renderInSpanish(
      <BackOfficeLayout>
        <RoadmapLayout>
          <h2>Roadmap</h2>
        </RoadmapLayout>
      </BackOfficeLayout>,
    );

    expect(languageOf(screen.getByRole("heading", { level: 1 }))).toBe("es");
    expect(languageOf(screen.getByRole("heading", { level: 2 }))).toBe("en");
  });
});

describe("the sign-in screen in a Spanish document", () => {
  it("speaks Spanish down to the shared pieces inside it", async () => {
    renderInSpanish(<LoginPage />);

    expect(languageOf(screen.getByRole("heading", { level: 1 }))).toBe("es");
    expect(languageOf(screen.getByTestId("login-form__submit"))).toBe("es");
    expect(languageOf(screen.getByText("Contraseña"))).toBe("es");
    expect(languageOf(screen.getByTestId("login-form__password-toggle"))).toBe("es");
    expect(screen.queryByText("(required)")).not.toBeInTheDocument();
    for (const suffix of screen.getAllByText("(obligatorio)")) {
      expect(languageOf(suffix)).toBe("es");
    }

    signIn();
    expect(languageOf(await screen.findByTestId("login-form__error"))).toBe("es");
  });

  it("asks for the second step in Spanish, refusals included", async () => {
    outcome = { kind: LoginOutcomeKind.SECOND_FACTOR_REQUIRED };
    renderInSpanish(<LoginPage />);
    signIn();

    const code = await screen.findByTestId("login-form__code");
    expect(languageOf(code)).toBe("es");
    expect(code).toHaveAccessibleName(/^Código de autenticación/);
    expect(languageOf(screen.getByRole("heading", { level: 1 }))).toBe("es");
    expect(languageOf(screen.getByText(/^Tu cuenta usa/))).toBe("es");
    expect(languageOf(screen.getByTestId("login-form__code-submit"))).toBe("es");
    expect(languageOf(screen.getByTestId("login-form__code-cancel"))).toBe("es");

    fireEvent.change(code, { target: { value: "123456" } });
    outcome = { kind: LoginOutcomeKind.INVALID_CREDENTIALS };
    fireEvent.click(screen.getByTestId("login-form__code-submit"));
    expect(languageOf(await screen.findByTestId("login-form__code-refused"))).toBe("es");
  });

  it.each([
    ["login-form__code-rate-limited", LoginOutcomeKind.RATE_LIMITED],
    ["login-form__second-step-error", LoginOutcomeKind.REQUEST_FAILED],
  ] as const)("shows the second step's %s notice in Spanish", async (testId, kind) => {
    outcome = { kind: LoginOutcomeKind.SECOND_FACTOR_REQUIRED };
    renderInSpanish(<LoginPage />);
    signIn();

    fireEvent.change(await screen.findByTestId("login-form__code"), {
      target: { value: "123456" },
    });
    outcome = { kind };
    fireEvent.click(screen.getByTestId("login-form__code-submit"));

    expect(languageOf(await screen.findByTestId(testId))).toBe("es");
  });

  it("shows the access wall in Spanish, and its way back returns to the form", async () => {
    outcome = { kind: LoginOutcomeKind.SUSPENDED };
    renderInSpanish(<LoginPage />);
    signIn();

    expect(languageOf(await screen.findByTestId("access-wall--suspended"))).toBe("es");
    fireEvent.click(screen.getByTestId("access-wall__sign-in--suspended"));
    expect(languageOf(screen.getByRole("heading", { level: 1 }))).toBe("es");
  });
});
