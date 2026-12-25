import { fireEvent } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { Locale } from "@/context/shared/i18n/domain/Locale";
import { LocaleTabSync } from "@/context/shared/i18n/infrastructure/ui/LocaleTabSync";
import { installCookieJar, removeCookieJar } from "../../../_cookieJar";
import { renderWithIntl } from "../../../_intl";

const router = { refresh: vi.fn() };
let pathname = "/backoffice";
let query = "";
vi.mock("next/navigation", () => ({
  useRouter: () => router,
  usePathname: () => pathname,
  useSearchParams: () => new URLSearchParams(query),
}));

function visibility(state: DocumentVisibilityState): void {
  vi.spyOn(document, "visibilityState", "get").mockReturnValue(state);
  fireEvent(document, new Event("visibilitychange"));
}

beforeEach(() => {
  router.refresh.mockClear();
  pathname = "/backoffice";
  query = "";
});
afterEach(() => {
  removeCookieJar();
  vi.restoreAllMocks();
});

describe("a tab follows the language chosen in another one", () => {
  it.each([
    ["it is shown again", () => visibility("visible")],
    ["its window takes the focus", () => fireEvent.focus(globalThis.window)],
  ])("when %s", (_case, comeBack) => {
    const { hold } = installCookieJar({ held: "erpify-locale=en" });
    renderWithIntl(<LocaleTabSync />, Locale.EN);
    comeBack();
    expect(router.refresh).not.toHaveBeenCalled();

    hold("erpify-locale=es");
    comeBack();
    expect(router.refresh).toHaveBeenCalledOnce();
  });

  it.each([
    ["the tab is being hidden", "erpify-locale=es", () => visibility("hidden")],
    ["nobody chose a language", "", () => visibility("visible")],
    ["the cookie names no supported language", "erpify-locale=fr", () => visibility("visible")],
    [
      "the browser is offline, where a refresh would reload the page",
      "erpify-locale=es",
      () => {
        vi.spyOn(navigator, "onLine", "get").mockReturnValue(false);
        visibility("visible");
      },
    ],
  ])("and leaves the page alone when %s", (_case, held, act) => {
    const { hold } = installCookieJar();
    renderWithIntl(<LocaleTabSync />, Locale.EN);
    hold(held);
    act();
    expect(router.refresh).not.toHaveBeenCalled();
  });

  it.each([
    ["a page", () => (pathname = "/backoffice/banks")],
    ["only a new query", () => (query = "page=2")],
  ])("when %s arrives whose refresh was dropped, once and not on every render", (_case, arrive) => {
    const { hold } = installCookieJar({ held: "erpify-locale=en" });
    const { rerender } = renderWithIntl(<LocaleTabSync />, Locale.EN);
    hold("erpify-locale=es");
    rerender(<LocaleTabSync />);
    expect(router.refresh).not.toHaveBeenCalled();

    arrive();
    rerender(<LocaleTabSync />);
    rerender(<LocaleTabSync />);
    expect(router.refresh).toHaveBeenCalledOnce();
  });

  it("stops listening once it is gone", () => {
    const { hold } = installCookieJar({ held: "erpify-locale=en" });
    const { unmount } = renderWithIntl(<LocaleTabSync />, Locale.EN);
    unmount();
    hold("erpify-locale=es");
    fireEvent.focus(globalThis.window);
    expect(router.refresh).not.toHaveBeenCalled();
  });
});
