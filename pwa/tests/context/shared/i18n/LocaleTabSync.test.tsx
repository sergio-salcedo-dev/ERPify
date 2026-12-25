import { fireEvent } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { Locale } from "@/context/shared/i18n/domain/Locale";
import { LocaleTabSync } from "@/context/shared/i18n/infrastructure/ui/LocaleTabSync";
import { installCookieJar, removeCookieJar } from "../../../_cookieJar";
import { renderWithIntl } from "../../../_intl";

const router = { refresh: vi.fn() };
vi.mock("next/navigation", () => ({ useRouter: () => router }));

function visibility(state: DocumentVisibilityState): void {
  vi.spyOn(document, "visibilityState", "get").mockReturnValue(state);
  fireEvent(document, new Event("visibilitychange"));
}

beforeEach(() => router.refresh.mockClear());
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
    installCookieJar({ held });
    renderWithIntl(<LocaleTabSync />, Locale.EN);
    act();
    expect(router.refresh).not.toHaveBeenCalled();
  });

  it("stops listening once it is gone", () => {
    installCookieJar({ held: "erpify-locale=es" });
    const { unmount } = renderWithIntl(<LocaleTabSync />, Locale.EN);
    unmount();
    fireEvent.focus(globalThis.window);
    expect(router.refresh).not.toHaveBeenCalled();
  });
});
