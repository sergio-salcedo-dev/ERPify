import { beforeEach, describe, expect, it, vi } from "vitest";
import { screen, waitFor, fireEvent, within } from "@testing-library/react";
import { renderWithIntl } from "../../../_intl";
import { misdeclaredWords } from "../../../_spokenLanguage";
import HealthPage from "@/app/backoffice/health/page";
import { Locale } from "@/context/shared/i18n/domain/Locale";
import { HealthCheck } from "@/context/backoffice/health/domain/HealthCheck";
import { telemetry } from "@/context/shared/observability/infrastructure";
import { HttpError } from "@/context/shared/http-client/domain/HttpError";
import type { ProblemDetails } from "@/context/shared/error/domain/ProblemDetails";

const backofficeRun = vi.hoisted(() => vi.fn());
const databaseRun = vi.hoisted(() => vi.fn());

vi.mock("@/context/shared/dependency-injection/infrastructure/Container", () => ({
  container: {
    get: (token: string) => {
      if (token === "BackOfficeCheckHealth") return { run: backofficeRun };
      if (token === "BackOfficeCheckDatabaseHealth") return { run: databaseRun };
      throw new Error(`Unexpected DI token ${token}`);
    },
  },
}));

const PROBLEM: ProblemDetails = {
  type: "health-check-failed",
  title: "Health check failed",
  status: 0,
  detail: "connection refused",
  instance: "0190ffff-aaaa-7bbb-8ccc-0d1e2f3a4b5c",
  "correlation-id": "0190ffff-aaaa-7bbb-8ccc-0d1e2f3a4b5d",
};

describe("HealthPage", () => {
  beforeEach(() => {
    vi.clearAllMocks();
  });

  it("reads the roll call from the banner's live region once both checks resolve", async () => {
    backofficeRun.mockResolvedValue(
      HealthCheck.fromPrimitives({
        status: "ok",
        service: "backoffice",
        datetime: "2026-06-02T10:00:00+02:00",
      }),
    );
    databaseRun.mockResolvedValue(
      HealthCheck.fromPrimitives({
        status: "ok",
        service: "database",
        datetime: "2026-06-02T10:00:00+02:00",
      }),
    );

    renderWithIntl(<HealthPage />);

    await waitFor(() => {
      expect(screen.getByTestId("backoffice-health__banner")).toHaveTextContent(
        "BackOffice API: Operational. Database: Operational.",
      );
    });
    expect(screen.getByTestId("backoffice-health__component-backoffice")).toHaveTextContent(
      "Operational",
    );
    expect(screen.getByTestId("backoffice-health__component-database")).toHaveTextContent(
      "Operational",
    );
  });

  it("keeps the refresh focusable while it checks, and starts no second check", async () => {
    backofficeRun.mockReturnValue(new Promise(() => undefined));
    databaseRun.mockReturnValue(new Promise(() => undefined));
    renderWithIntl(<HealthPage />);

    const refresh = screen.getByTestId("backoffice-health__refresh");
    expect(refresh).toBeEnabled();
    expect(refresh).toHaveAttribute("aria-disabled", "true");

    fireEvent.click(refresh);
    expect(backofficeRun).toHaveBeenCalledTimes(1);
  });

  it("re-runs both checks and shows the checking roll call on refresh", async () => {
    backofficeRun.mockResolvedValue(
      HealthCheck.fromPrimitives({
        status: "ok",
        service: "backoffice",
        datetime: "2026-06-02T10:00:00+02:00",
      }),
    );
    databaseRun.mockResolvedValue(
      HealthCheck.fromPrimitives({
        status: "ok",
        service: "database",
        datetime: "2026-06-02T10:00:00+02:00",
      }),
    );

    renderWithIntl(<HealthPage />);
    await waitFor(() => expect(backofficeRun).toHaveBeenCalledTimes(1));

    fireEvent.click(screen.getByTestId("backoffice-health__refresh"));

    // The default MONITORED_COMPONENTS is fixed, so every refresh reports CHECKING for both
    // and each sentence ends once, without the ellipsis the pill carries.
    expect(screen.getByTestId("backoffice-health__banner")).toHaveTextContent(
      "BackOffice API: Checking. Database: Checking.",
    );
    await waitFor(() => expect(backofficeRun).toHaveBeenCalledTimes(2));
  });

  it("reports a degraded component in the roll call and renders its problem", async () => {
    backofficeRun.mockResolvedValue(
      HealthCheck.fromPrimitives({
        status: "ok",
        service: "backoffice",
        datetime: "2026-06-02T10:00:00+02:00",
      }),
    );
    databaseRun.mockRejectedValue(new HttpError(PROBLEM));

    renderWithIntl(<HealthPage />);

    await waitFor(() => {
      expect(screen.getByTestId("backoffice-health__banner")).toHaveTextContent(
        "BackOffice API: Operational. Database: Disrupted.",
      );
    });
    expect(screen.getByText(PROBLEM.title)).toBeInTheDocument();
  });

  it("says which component each problem belongs to", async () => {
    backofficeRun.mockRejectedValue(new HttpError(PROBLEM));
    databaseRun.mockRejectedValue(new HttpError({ ...PROBLEM, title: "No connection" }));

    renderWithIntl(<HealthPage />);

    const database = await screen.findByTestId("backoffice-health__problem-database");
    expect(within(database).getByRole("heading", { name: "Database" })).toBeInTheDocument();
    expect(database).toHaveTextContent("No connection");
    const api = screen.getByTestId("backoffice-health__problem-backoffice");
    expect(within(api).getByRole("heading", { name: "BackOffice API" })).toBeInTheDocument();
    expect(api).toHaveTextContent(PROBLEM.title);
  });
});

describe("what a failed health check reports", () => {
  beforeEach(() => {
    vi.clearAllMocks();
    vi.spyOn(telemetry, "warn").mockImplementation(() => {});
    vi.spyOn(telemetry, "error").mockImplementation(() => {});
  });

  it.each([
    ["an answer", new HttpError(PROBLEM), 1, 0],
    ["an error of the page", new TypeError("x"), 0, 1],
  ])("is one record for %s", async (_what, cause, warned, errored) => {
    databaseRun.mockRejectedValue(cause);
    backofficeRun.mockResolvedValue(
      HealthCheck.fromPrimitives({
        status: "ok",
        service: "backoffice",
        datetime: "2026-06-02T10:00:00Z",
      }),
    );
    renderWithIntl(<HealthPage />);

    await waitFor(() =>
      expect(screen.getByTestId("backoffice-health__refresh")).not.toHaveAttribute("aria-disabled"),
    );
    expect(telemetry.warn).toHaveBeenCalledTimes(warned);
    expect(telemetry.error).toHaveBeenCalledTimes(errored);
  });
});

describe("HealthPage in Spanish", () => {
  const OK = HealthCheck.fromPrimitives({
    status: "ok",
    service: "backoffice",
    datetime: "2026-06-02T10:00:00+02:00",
  });

  function renderPage(): void {
    renderWithIntl(
      <div lang={Locale.ES}>
        <HealthPage />
      </div>,
      Locale.ES,
    );
  }

  beforeEach(() => {
    vi.clearAllMocks();
    backofficeRun.mockResolvedValue(OK);
  });

  it("speaks Spanish throughout, the roll call read out included", async () => {
    databaseRun.mockResolvedValue(OK);
    renderPage();

    expect(screen.getByRole("status")).toHaveTextContent("Comprobando el estado del sistema…");
    await waitFor(() => {
      expect(screen.getByRole("status")).toHaveTextContent(
        "API del back office: en funcionamiento. Base de datos: en funcionamiento.",
      );
    });
    expect(screen.getByRole("heading", { level: 1 })).toHaveTextContent("Estado del sistema");
    expect(screen.getByRole("button", { name: "Actualizar" })).not.toHaveAttribute("aria-disabled");
    expect(misdeclaredWords()).toEqual([]);
  });

  it("explains a check that failed without an answer in Spanish, and never the raw cause", async () => {
    databaseRun.mockRejectedValue(new TypeError("Cannot read properties of undefined"));
    renderPage();

    await waitFor(() => {
      expect(screen.getByRole("status")).toHaveTextContent(
        "API del back office: en funcionamiento. Base de datos: servicio interrumpido.",
      );
    });
    expect(screen.getByText("Error inesperado")).toBeInTheDocument();
    expect(document.body).not.toHaveTextContent("Cannot read properties");
  });
});
