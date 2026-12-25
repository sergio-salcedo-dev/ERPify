import { beforeEach, describe, expect, it, vi } from "vitest";
import { problemOf } from "@/context/shared/error/infrastructure/problemOf";
import { useProblemText } from "@/components/erpify/useProblemText";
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

    const { result } = renderHookWithIntl(() => useProblemText(problem), Locale.ES);
    expect(result.current).toEqual({
      title: SENT.title,
      titleLang: Locale.EN,
      detail: SENT.detail,
      detailLang: Locale.EN,
    });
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

  it("never shows a detail put on a failure of the page", () => {
    const problem = { ...problemOf("no error object at all"), detail: "The reader is closed." };
    const { result } = renderHookWithIntl(() => useProblemText(problem), Locale.ES);
    expect(result.current.detail).toBe(
      "Algo ha fallado en esta página. Recárgala e inténtalo de nuevo.",
    );
    expect(result.current.detailLang).toBe(Locale.ES);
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
    const { result } = renderHookWithIntl(() => useProblemText(problem), locale);
    expect(result.current).toEqual({ title, titleLang: locale, detail, detailLang: locale });
  });
});
