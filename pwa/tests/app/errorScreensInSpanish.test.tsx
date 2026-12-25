import type { ReactElement } from "react";
import { screen } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import MaintenancePage from "@/app/(errors)/maintenance/page";
import OfflinePage from "@/app/(errors)/offline/page";
import RateLimitedPage from "@/app/(errors)/rate-limited/page";
import UnauthenticatedPage from "@/app/(errors)/unauthenticated/page";
import UnauthorizedPage from "@/app/(errors)/unauthorized/page";
import ErrorBoundary from "@/app/error";
import NotFound from "@/app/not-found";
import { telemetry } from "@/context/shared/observability/infrastructure";
import { Locale } from "@/context/shared/i18n/domain/Locale";
import { renderWithIntl } from "../_intl";

const nav = { pathname: "/" };
vi.mock("next/navigation", () => ({
  useRouter: () => ({ back: vi.fn(), push: vi.fn(), replace: vi.fn() }),
  usePathname: () => nav.pathname,
}));

const boundary = <ErrorBoundary error={new Error("boom")} reset={() => {}} />;

/** The screen, its status line, its title and the opening of its description, as a Spanish reader meets them. */
const SCREENS: ReadonlyArray<[string, ReactElement, string, string, string]> = [
  [
    "not-found",
    <NotFound key="404" />,
    "Error 404",
    "Página no encontrada",
    "La página que buscas",
  ],
  [
    "unauthorized",
    <UnauthorizedPage key="403" />,
    "Error 403",
    "Acceso denegado",
    "No tienes permiso",
  ],
  [
    "unauthenticated",
    <UnauthenticatedPage key="401" />,
    "Error 401",
    "Inicio de sesión necesario",
    "Tu sesión ha caducado",
  ],
  [
    "maintenance",
    <MaintenancePage key="503" />,
    "Interrupción temporal",
    "Servicio no disponible",
    "Erpify no puede acceder",
  ],
  [
    "offline",
    <OfflinePage key="offline" />,
    "Sin conexión",
    "No tienes conexión",
    "Erpify no ha podido acceder a la red",
  ],
  [
    "rate-limited",
    <RateLimitedPage key="429" />,
    "Error 429",
    "Demasiadas solicitudes",
    "Has alcanzado",
  ],
  ["error-page", boundary, "Error 500", "Algo ha salido mal", "Ha ocurrido un problema inesperado"],
];

beforeEach(() => {
  nav.pathname = "/";
  vi.spyOn(telemetry, "error").mockImplementation(() => {});
});
afterEach(() => vi.restoreAllMocks());

describe("the error screens speak Spanish to a Spanish reader", () => {
  it.each(SCREENS)("%s", (testId, element, status, title, description) => {
    renderWithIntl(element, Locale.ES);

    expect(screen.getByTestId(`${testId}__status`)).toHaveTextContent(status);
    expect(screen.getByRole("heading", { level: 1 })).toHaveTextContent(title);
    expect(screen.getByTestId(`${testId}__description`).textContent).toContain(description);
    expect(screen.getByTestId(testId).closest('[lang="en"]')).toBeNull();
    expect(screen.getByTestId("error-actions__back-button")).toHaveAccessibleName("Volver atrás");
  });

  it("promise nothing the application does not do while offline", () => {
    renderWithIntl(<OfflinePage />, Locale.ES);
    expect(screen.getByTestId("offline__description")).toHaveTextContent(
      /^Erpify no ha podido acceder a la red\. Revisa tu conexión e inténtalo de nuevo\.$/,
    );
  });
});

describe("an action of an error screen is called what it shows (WCAG 2.5.3)", () => {
  it.each([
    ["/", Locale.EN],
    ["/", Locale.ES],
    ["/backoffice/banks", Locale.EN],
    ["/backoffice/banks", Locale.ES],
  ])("under %s in %s", (pathname, locale) => {
    nav.pathname = pathname;
    renderWithIntl(
      <>
        <MaintenancePage />
        {boundary}
      </>,
      locale,
    );
    const actions = [...screen.getAllByRole("link"), ...screen.getAllByRole("button")];
    expect(actions.length).toBeGreaterThanOrEqual(6);
    for (const action of actions) {
      expect(action).toHaveAccessibleName(action.textContent ?? "");
    }
  });
});
