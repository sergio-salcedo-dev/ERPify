import { render, screen } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { RootErrorBoundary } from "@/context/shared/error/infrastructure/ui";
import { telemetry } from "@/context/shared/observability/infrastructure";
import { installCookieJar, removeCookieJar } from "../../../../../_cookieJar";

vi.mock("next/navigation", () => ({
  useRouter: () => ({ back: vi.fn(), push: vi.fn() }),
  usePathname: () => "/",
}));

const ENGLISH = "The application could not start";
const SPANISH = "La aplicación no ha podido iniciarse";

beforeEach(() => {
  vi.spyOn(telemetry, "error").mockImplementation(() => {});
});
afterEach(() => {
  removeCookieJar();
  vi.restoreAllMocks();
  document.documentElement.removeAttribute("lang");
});

/** A layout that crashed on the server leaves a document declaring no language at all. */
describe("the root error screen finds the reader's language without the root layout", () => {
  it.each([
    ["the document's", "en", "erpify-locale=es", ["es-ES"], ENGLISH],
    ["the choice stored on this browser", "", "erpify-locale=en", ["es-ES"], ENGLISH],
    ["the browser's own", "", "", ["fr-FR", "en-GB"], ENGLISH],
    ["the browser's, past an unsupported choice", "", "erpify-locale=fr", ["en"], ENGLISH],
    ["the product's when nothing answers", "xx", "", ["fr-FR"], SPANISH],
  ])("%s", (_case, lang, held, languages, title) => {
    document.documentElement.lang = lang;
    installCookieJar({ held });
    vi.spyOn(navigator, "languages", "get").mockReturnValue(languages);

    render(<RootErrorBoundary error={new Error("boom")} reset={() => {}} />);
    expect(screen.getByTestId("global-error__title")).toHaveTextContent(title);
  });
});
