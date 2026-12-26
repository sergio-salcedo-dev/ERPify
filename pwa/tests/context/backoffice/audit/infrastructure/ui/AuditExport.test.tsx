import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, fireEvent, screen, waitFor } from "@testing-library/react";
import { renderWithIntl } from "../../../../../_intl";
import { resetAnnouncer } from "@/components/erpify/liveAnnouncer";
import { AuditExport } from "@/context/backoffice/audit/infrastructure/ui/AuditExport";
import {
  type AuditTimelineExporter,
  type AuditTimelineQuery,
  CsvSeparator,
} from "@/context/backoffice/audit/domain/AuditTimelineExporter";
import { HttpError } from "@/context/shared/http-client/domain/HttpError";
import { Locale } from "@/context/shared/i18n/domain/Locale";

const exportTimeline = vi.fn<AuditTimelineExporter["export"]>();
const saveFile = vi.fn();

vi.mock("@/context/shared/dependency-injection/infrastructure/Container", () => ({
  container: { get: () => ({ export: exportTimeline }) },
}));
vi.mock("@/context/backoffice/audit/infrastructure/saveFile", () => ({
  saveFile: (...args: unknown[]) => saveFile(...args),
}));

const QUERY: AuditTimelineQuery = {
  filters: [{ field: "level", operator: "eq", value: "security" }],
  sort: null,
};
const OTHER_QUERY: AuditTimelineQuery = { filters: [], sort: null };
const FILE = { name: "audit-trail-2026-12-25.csv", content: new Blob(["id"]) };

function problem(type: string, status: number): HttpError {
  return new HttpError({
    type,
    title: `API: ${type}`,
    status,
    instance: "i",
    "correlation-id": "c",
  });
}

const button = (): HTMLElement => screen.getByTestId("audit-export__button");
const press = (): void => {
  fireEvent.click(button());
};

beforeEach(() => {
  exportTimeline.mockReset();
  saveFile.mockReset();
});

afterEach(() => resetAnnouncer());

describe("AuditExport", () => {
  it("exports what the screen is filtered by, saves the file and says so", async () => {
    exportTimeline.mockResolvedValue(FILE);
    renderWithIntl(<AuditExport query={QUERY} />);

    press();

    await waitFor(() => expect(saveFile).toHaveBeenCalledExactlyOnceWith(FILE));
    expect(exportTimeline).toHaveBeenCalledExactlyOnceWith(QUERY, {
      separator: CsvSeparator.Comma,
      signal: expect.any(AbortSignal),
    });
    expect(await screen.findByTestId("audit-export__done")).toHaveTextContent(FILE.name);
    await waitFor(() =>
      expect(document.querySelector("[data-live-announcer]")).toHaveTextContent(FILE.name),
    );
  });

  it("warns, on the control itself, that a downloaded file is beyond a later erasure", () => {
    renderWithIntl(<AuditExport query={QUERY} />);

    expect(button()).toHaveAccessibleDescription(/does not erase it from the file/);
  });

  it("stays focusable while it works, says it is working and ignores a second press", async () => {
    let finish = (_file: typeof FILE): void => undefined;
    exportTimeline.mockReturnValue(new Promise((resolve) => (finish = resolve)));
    renderWithIntl(<AuditExport query={QUERY} />);

    button().focus();
    press();
    press();

    expect(exportTimeline).toHaveBeenCalledTimes(1);
    expect(button()).toHaveFocus();
    expect(button()).toHaveAttribute("aria-disabled", "true");
    expect(button()).toHaveAccessibleName("Exporting…");
    await waitFor(() =>
      expect(document.querySelector("[data-live-announcer]")).toHaveTextContent("Exporting…"),
    );

    await act(async () => finish(FILE));
    expect(button()).not.toHaveAttribute("aria-disabled");
  });

  it.each([
    ["audit-export-too-large", 422],
    ["rate-limited", 429],
    ["forbidden", 403],
    ["network-error", 0],
  ])("shows %s as an alert, saves nothing and can be pressed again", async (type, status) => {
    exportTimeline.mockRejectedValueOnce(problem(type, status)).mockResolvedValueOnce(FILE);
    renderWithIntl(<AuditExport query={QUERY} />);

    press();

    expect(await screen.findByRole("alert")).toHaveAttribute("data-problem-type", type);
    expect(saveFile).not.toHaveBeenCalled();

    press();
    await waitFor(() => expect(saveFile).toHaveBeenCalledTimes(1));
    expect(screen.queryByRole("alert")).not.toBeInTheDocument();
  });

  it("says an outcome belongs to the previous filters once those on screen have changed", async () => {
    exportTimeline.mockRejectedValue(problem("audit-export-too-large", 422));
    const { rerender } = renderWithIntl(<AuditExport query={QUERY} />);
    press();
    await screen.findByRole("alert");
    expect(screen.queryByTestId("audit-export__previous")).not.toBeInTheDocument();

    rerender(<AuditExport query={OTHER_QUERY} />);

    expect(screen.getByRole("alert")).toBeInTheDocument();
    expect(screen.getByTestId("audit-export__previous")).toBeInTheDocument();
  });

  it("shows and announces a file that arrives after the filters changed as the previous filters'", async () => {
    let finish = (_file: typeof FILE): void => undefined;
    exportTimeline.mockReturnValue(new Promise((resolve) => (finish = resolve)));
    const { rerender } = renderWithIntl(<AuditExport query={QUERY} />);
    press();
    rerender(<AuditExport query={OTHER_QUERY} />);

    await act(async () => finish(FILE));

    expect(saveFile).toHaveBeenCalledExactlyOnceWith(FILE);
    expect(screen.getByTestId("audit-export__done")).toHaveTextContent(
      `${FILE.name} downloaded. It holds what the previous filters matched`,
    );
    await waitFor(() =>
      expect(document.querySelector("[data-live-announcer]")).toHaveTextContent(/previous filters/),
    );
  });

  it("shows and announces a refusal that arrives after the filters changed as the previous filters'", async () => {
    let refuse = (_error: HttpError): void => undefined;
    exportTimeline.mockReturnValue(new Promise((_resolve, reject) => (refuse = reject)));
    const { rerender } = renderWithIntl(<AuditExport query={QUERY} />);
    press();
    rerender(<AuditExport query={OTHER_QUERY} />);

    await act(async () => refuse(problem("audit-export-too-large", 422)));

    expect(screen.getByRole("alert")).toHaveAttribute(
      "data-problem-type",
      "audit-export-too-large",
    );
    expect(screen.getByTestId("audit-export__previous")).toHaveTextContent(
      /previous filters failed/,
    );
    await waitFor(() =>
      expect(document.querySelector("[data-live-announcer]")).toHaveTextContent(
        /previous filters failed/,
      ),
    );
  });

  it("gives the request up, and saves nothing, once the person has left the screen", async () => {
    let finish = (_file: typeof FILE): void => undefined;
    exportTimeline.mockReturnValue(new Promise((resolve) => (finish = resolve)));
    const { unmount } = renderWithIntl(<AuditExport query={QUERY} />);
    press();
    const signal = exportTimeline.mock.calls[0][1].signal;
    expect(signal?.aborted).toBe(false);

    unmount();
    expect(signal?.aborted).toBe(true);
    await act(async () => finish(FILE));

    expect(saveFile).not.toHaveBeenCalled();
  });

  it("speaks Spanish on a Spanish page, and asks for the separator Spanish spreadsheets use", async () => {
    exportTimeline.mockResolvedValue(FILE);
    renderWithIntl(<AuditExport query={QUERY} />, Locale.ES);

    expect(button()).toHaveAccessibleName("Exportar CSV");
    press();

    await waitFor(() => expect(saveFile).toHaveBeenCalledTimes(1));
    expect(exportTimeline.mock.calls[0][1].separator).toBe(CsvSeparator.Semicolon);
  });
});
