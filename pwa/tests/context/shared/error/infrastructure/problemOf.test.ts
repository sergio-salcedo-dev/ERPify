import { beforeEach, describe, expect, it, vi } from "vitest";
import { problemOf } from "@/context/shared/error/infrastructure/problemOf";
import { useWordedProblem } from "@/context/shared/error/infrastructure/ui/useWordedProblem";
import { HttpError } from "@/context/shared/http-client/domain/HttpError";
import { Locale } from "@/context/shared/i18n/domain/Locale";
import { telemetry } from "@/context/shared/observability/infrastructure";
import { renderHookWithIntl } from "../../../../_intl";

const SENT = {
  type: "bank-in-use",
  title: "Bank in use",
  status: 409,
  detail: "It holds accounts.",
  instance: "i",
  "correlation-id": "c",
};

describe("a failure turned into a problem", () => {
  beforeEach(() => {
    vi.restoreAllMocks();
    vi.spyOn(telemetry, "error").mockImplementation(() => {});
  });

  it("keeps what the server sent, reports nothing and leaves its words alone", () => {
    const problem = problemOf(new HttpError(SENT));
    expect(problem).toBe(SENT);
    expect(telemetry.error).not.toHaveBeenCalled();

    const { result } = renderHookWithIntl(() => useWordedProblem(problem), Locale.ES);
    expect(result.current).toEqual({ problem: SENT, lang: undefined });
  });

  it("reports the cause of any other failure and keeps its message out of the problem", () => {
    const cause = new Error("x is not a function");
    const problem = problemOf(cause);
    expect(telemetry.error).toHaveBeenCalledWith(expect.any(String), {
      scope: "error:page",
      cause,
    });
    expect(JSON.stringify(problem)).not.toContain("is not a function");
  });

  it.each([
    [Locale.EN, "Unexpected error", "Something failed on this page. Reload it and try again."],
    [
      Locale.ES,
      "Error inesperado",
      "Algo ha fallado en esta página. Recárgala e inténtalo de nuevo.",
    ],
  ])("words it in %s, with a next step", (locale, title, detail) => {
    const problem = problemOf("no error object at all");
    const { result } = renderHookWithIntl(() => useWordedProblem(problem), locale);
    expect(result.current.problem).toEqual({ ...problem, title, detail });
    expect(result.current.lang).toBe(locale);
  });

  it("words nothing where nothing failed", () => {
    const { result } = renderHookWithIntl(() => useWordedProblem(null));
    expect(result.current).toEqual({ problem: null, lang: undefined });
  });
});
