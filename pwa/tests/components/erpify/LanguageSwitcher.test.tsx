import { act, fireEvent, render, screen, within } from "@testing-library/react";
import { NextIntlClientProvider } from "next-intl";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { LanguageSwitcher } from "@/components/erpify";
import { resetAnnouncer } from "@/components/erpify/liveAnnouncer";
import { Locale } from "@/context/shared/i18n/domain/Locale";
import { CATALOGUES } from "@/context/shared/i18n/infrastructure/catalogues";
import { LanguagePreferenceContext } from "@/context/shared/preferences/infrastructure/ui/LanguagePreferenceContext";
import { installCookieJar, removeCookieJar } from "../../_cookieJar";

const router = { refresh: vi.fn(), push: vi.fn(), replace: vi.fn() };
vi.mock("next/navigation", () => ({ useRouter: () => router }));

const { warning } = vi.hoisted(() => ({ warning: vi.fn() }));
vi.mock("@/context/shared/notification/infrastructure/Toast", () => ({
  toastNotifier: { warning },
}));

let write: ReturnType<typeof installCookieJar>["write"];

/** The page as the server renders it in `locale`, holding two switchers as the back office can. */
function page(locale: Locale, withFirst = true) {
  return (
    <NextIntlClientProvider locale={locale} messages={CATALOGUES[locale]} timeZone="UTC">
      <input aria-label="Draft" defaultValue="" />
      {withFirst ? <LanguageSwitcher testId="first" /> : null}
      <LanguageSwitcher testId="second" />
    </NextIntlClientProvider>
  );
}

function spoken(): string {
  return document.querySelector("[data-live-announcer]")?.textContent ?? "";
}

beforeEach(() => {
  vi.useFakeTimers();
  vi.clearAllMocks();
  ({ write } = installCookieJar());
});

afterEach(() => {
  resetAnnouncer();
  removeCookieJar();
  vi.restoreAllMocks();
  vi.useRealTimers();
});

describe("LanguageSwitcher", () => {
  it("offers each language under its own name, and says which one is current", () => {
    render(page(Locale.ES));

    const group = within(screen.getByTestId("first"));
    expect(screen.getAllByRole("group", { name: "Idioma" })[0]).toBe(screen.getByTestId("first"));
    expect(group.getByRole("button", { name: "Español" })).toHaveAttribute("aria-pressed", "true");
    const english = group.getByRole("button", { name: "English" });
    expect(english).toHaveAttribute("aria-pressed", "false");
    expect(english).toHaveAttribute("lang", "en");
  });

  it("remembers the choice and refreshes the page in place, never navigating", () => {
    render(page(Locale.ES));
    fireEvent.click(screen.getByTestId("first--en"));

    expect(write).toHaveBeenCalledExactlyOnceWith(expect.stringMatching(/^erpify-locale=en;/));
    expect(router.refresh).toHaveBeenCalledOnce();
    expect(router.push).not.toHaveBeenCalled();
    expect(router.replace).not.toHaveBeenCalled();
  });

  it.each([Locale.EN, Locale.ES])(
    "hands every choice this browser holds to the person's preferences (%s)",
    (chosen) => {
      const remember = vi.fn();
      render(
        <LanguagePreferenceContext.Provider value={remember}>
          {page(Locale.ES)}
        </LanguagePreferenceContext.Provider>,
      );
      fireEvent.click(screen.getByTestId(`first--${chosen}`));

      expect(remember).toHaveBeenCalledExactlyOnceWith(chosen);
      expect(router.refresh).toHaveBeenCalledOnce();
    },
  );

  it.each([
    ["the browser refuses the cookie", () => installCookieJar({ blocked: true })],
    ["the browser is offline", () => vi.spyOn(navigator, "onLine", "get").mockReturnValue(false)],
  ])("hands over nothing when %s, since nothing changed", (_case, arrange) => {
    arrange();
    const remember = vi.fn();
    render(
      <LanguagePreferenceContext.Provider value={remember}>
        {page(Locale.ES)}
      </LanguagePreferenceContext.Provider>,
    );
    fireEvent.click(screen.getByTestId("first--en"));

    expect(remember).not.toHaveBeenCalled();
  });

  it("confirms the language already spoken: it is stored and the page is brought up to date", () => {
    render(page(Locale.ES));
    fireEvent.click(screen.getByTestId("first--es"));

    expect(write).toHaveBeenCalledExactlyOnceWith(expect.stringMatching(/^erpify-locale=es;/));
    expect(router.refresh).toHaveBeenCalledOnce();
    act(() => vi.advanceTimersByTime(200));
    expect(spoken()).toBe("");
  });

  it("lets the last press win while an earlier one is still arriving", () => {
    render(page(Locale.ES));
    fireEvent.click(screen.getByTestId("first--en"));
    fireEvent.click(screen.getByTestId("first--es"));

    expect(document.cookie).toBe("erpify-locale=es");
    expect(router.refresh).toHaveBeenCalledTimes(2);
  });

  it.each([Locale.EN, Locale.ES])(
    "says so, and refreshes nothing, when the browser does not keep the choice (%s)",
    (locale) => {
      installCookieJar({ blocked: true });
      render(page(locale));
      fireEvent.click(screen.getByTestId("first--en"));

      expect(router.refresh).not.toHaveBeenCalled();
      expect(warning).toHaveBeenCalledExactlyOnceWith(
        CATALOGUES[locale].components.language.notStored,
        expect.anything(),
      );
    },
  );

  it("refuses to switch offline, where a refresh would reload the page and drop its state", () => {
    vi.spyOn(navigator, "onLine", "get").mockReturnValue(false);
    render(page(Locale.ES));
    fireEvent.click(screen.getByTestId("first--en"));

    expect(write).not.toHaveBeenCalled();
    expect(router.refresh).not.toHaveBeenCalled();
    expect(warning).toHaveBeenCalledExactlyOnceWith(
      CATALOGUES.es.components.language.offline,
      expect.anything(),
    );
  });

  it("announces the change even when the switcher that was pressed is gone by then", () => {
    const { rerender } = render(page(Locale.ES));
    fireEvent.click(screen.getByTestId("first--en"));
    rerender(page(Locale.ES, false));
    rerender(page(Locale.EN, false));
    act(() => vi.advanceTimersByTime(200));

    expect(spoken()).toBe("Language changed to English.");
  });

  it("keeps the focus and what was typed, and announces the change once, in the new language", () => {
    const { rerender } = render(page(Locale.ES));
    fireEvent.change(screen.getByLabelText("Draft"), { target: { value: "half a thought" } });
    const english = screen.getByTestId("first--en");
    english.focus();
    fireEvent.click(english);
    act(() => vi.advanceTimersByTime(200));
    expect(spoken()).toBe("");

    rerender(page(Locale.EN));
    act(() => vi.advanceTimersByTime(200));

    expect(document.activeElement).toBe(english);
    expect(english).toHaveAttribute("aria-pressed", "true");
    expect(screen.getByLabelText("Draft")).toHaveValue("half a thought");
    expect(document.querySelectorAll("[data-live-announcer]")).toHaveLength(1);
    expect(spoken()).toBe("Language changed to English.");
  });

  it("stays silent when the language changes by another hand", () => {
    const { rerender } = render(page(Locale.ES));
    rerender(page(Locale.EN));
    act(() => vi.advanceTimersByTime(200));

    expect(spoken()).toBe("");
  });
});
