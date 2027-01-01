import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { NextIntlClientProvider } from "next-intl";
import { ThemeProvider } from "next-themes";

const read = vi.fn();
const save = vi.fn();
vi.mock("@/context/shared/dependency-injection/infrastructure/Container", () => ({
  container: {
    get: () => ({
      read: (...args: unknown[]) => read(...args),
      save: (...args: unknown[]) => save(...args),
    }),
  },
}));

const session = vi.hoisted(() => ({ userId: null as string | null }));
vi.mock("@/context/shared/access/application/useSession", () => ({
  useSession: () => ({
    session: session.userId === null ? null : { user: { id: session.userId } },
  }),
}));

const router = { refresh: vi.fn() };
vi.mock("next/navigation", () => ({ useRouter: () => router }));

const toastError = vi.fn();
vi.mock("@/context/shared/notification/infrastructure/Toast", () => ({
  toastNotifier: { error: (...args: unknown[]) => toastError(...args) },
}));

const telemetryWarn = vi.fn();
vi.mock("@/context/shared/observability/infrastructure", () => ({
  telemetry: { warn: (...args: unknown[]) => telemetryWarn(...args) },
}));

import { UserPreferencesProvider } from "@/context/shared/preferences/infrastructure/ui/UserPreferencesProvider";
import { useThemePreference } from "@/context/shared/preferences/application/useThemePreference";
import { Theme, THEME_STORAGE_KEY } from "@/context/shared/theme/domain/Theme";
import { useLanguagePreference } from "@/context/shared/preferences/application/useLanguagePreference";
import { Locale } from "@/context/shared/i18n/domain/Locale";
import { CATALOGUES } from "@/context/shared/i18n/infrastructure/catalogues";
import { BrowserUnclaimedChoice } from "@/context/shared/preferences/infrastructure/BrowserUnclaimedChoice";
import { installCookieJar, removeCookieJar } from "../../../_cookieJar";
import { renderWithIntl } from "../../../_intl";

function Probe() {
  const { theme, choose, state } = useThemePreference();
  return (
    <>
      <span data-testid="probe__theme">{theme}</span>
      <span data-testid="probe__state">{state}</span>
      <button type="button" data-testid="probe__dark" onClick={() => choose(Theme.DARK)}>
        dark
      </button>
      <button
        type="button"
        data-testid="probe__next"
        onClick={() => choose((current) => (current === Theme.LIGHT ? Theme.DARK : Theme.LIGHT))}
      >
        next
      </button>
    </>
  );
}

function tree() {
  return (
    <ThemeProvider
      attribute="class"
      defaultTheme={Theme.SYSTEM}
      enableSystem
      storageKey={THEME_STORAGE_KEY}
      disableTransitionOnChange
    >
      <UserPreferencesProvider>
        <Probe />
      </UserPreferencesProvider>
    </ThemeProvider>
  );
}

beforeEach(() => {
  vi.resetAllMocks();
  session.userId = null;
  localStorage.clear();
  document.documentElement.className = "";
  Object.defineProperty(globalThis, "matchMedia", {
    configurable: true,
    writable: true,
    value: () => ({
      matches: false,
      media: "(prefers-color-scheme: dark)",
      onchange: null,
      addEventListener: () => undefined,
      removeEventListener: () => undefined,
      addListener: () => undefined,
      removeListener: () => undefined,
      dispatchEvent: () => true,
    }),
  });
});

afterEach(() => {
  localStorage.clear();
});

describe("<UserPreferencesProvider>", () => {
  it("asks the server nothing while nobody is signed in, and still applies a choice", async () => {
    renderWithIntl(tree());

    fireEvent.click(screen.getByTestId("probe__dark"));

    await waitFor(() => expect(screen.getByTestId("probe__theme")).toHaveTextContent("dark"));
    expect(read).not.toHaveBeenCalled();
    expect(save).not.toHaveBeenCalled();
    expect(screen.getByTestId("probe__state")).toHaveTextContent("idle");
  });

  it("applies the theme the server holds once somebody is signed in, over the cached one", async () => {
    localStorage.setItem(THEME_STORAGE_KEY, Theme.LIGHT);
    session.userId = "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b";
    read.mockResolvedValue({ theme: Theme.DARK, language: null });

    renderWithIntl(tree());

    await waitFor(() => expect(screen.getByTestId("probe__theme")).toHaveTextContent("dark"));
    expect(read).toHaveBeenCalledTimes(1);
    await waitFor(() => expect(document.documentElement).toHaveClass("dark"));
    // The cache next-themes paints from on the next visit now agrees with the server.
    expect(localStorage.getItem(THEME_STORAGE_KEY)).toBe(Theme.DARK);
  });

  it("keeps the device theme of a person who never chose and stores it for them", async () => {
    localStorage.setItem(THEME_STORAGE_KEY, Theme.DARK);
    new BrowserUnclaimedChoice("theme").markUnclaimed();
    session.userId = "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b";
    read.mockResolvedValue({ theme: null, language: null });
    save.mockResolvedValue(undefined);

    renderWithIntl(tree());

    await waitFor(() => expect(save).toHaveBeenCalledExactlyOnceWith({ theme: Theme.DARK }));
    expect(screen.getByTestId("probe__theme")).toHaveTextContent("dark");
    await waitFor(() => expect(document.documentElement).toHaveClass("dark"));
    expect(toastError).not.toHaveBeenCalled();
  });

  it("stores nothing for a person who never chose on a device that never chose either", async () => {
    session.userId = "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b";
    read.mockResolvedValue({ theme: null, language: null });

    renderWithIntl(tree());

    await waitFor(() => expect(read).toHaveBeenCalledTimes(1));
    expect(save).not.toHaveBeenCalled();
    expect(screen.getByTestId("probe__theme")).toHaveTextContent("system");
  });

  it("derives each of two choices made in one tick from the one before it", () => {
    renderWithIntl(tree());

    act(() => {
      screen.getByTestId("probe__next").click();
      screen.getByTestId("probe__next").click();
    });

    // system → light → dark: the second click must not start from the theme of the last render.
    expect(screen.getByTestId("probe__theme")).toHaveTextContent("dark");
  });

  it("reads again for the next person who signs in on the same device", async () => {
    session.userId = "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b";
    read
      .mockResolvedValueOnce({ theme: Theme.DARK, language: null })
      .mockResolvedValueOnce({ theme: Theme.LIGHT, language: null });
    const view = renderWithIntl(tree());
    await waitFor(() => expect(screen.getByTestId("probe__theme")).toHaveTextContent("dark"));

    session.userId = "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5c";
    view.rerender(tree());

    await waitFor(() => expect(screen.getByTestId("probe__theme")).toHaveTextContent("light"));
    expect(read).toHaveBeenCalledTimes(2);
  });

  it("applies a choice at once, stores it and reports it saved", async () => {
    session.userId = "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b";
    read.mockResolvedValue({ theme: Theme.LIGHT, language: null });
    let acknowledge: () => void = () => undefined;
    save.mockReturnValue(
      new Promise<void>((resolve) => {
        acknowledge = resolve;
      }),
    );
    renderWithIntl(tree());
    await waitFor(() => expect(screen.getByTestId("probe__theme")).toHaveTextContent("light"));

    fireEvent.click(screen.getByTestId("probe__dark"));

    await waitFor(() => expect(screen.getByTestId("probe__theme")).toHaveTextContent("dark"));
    expect(screen.getByTestId("probe__state")).toHaveTextContent("saving");
    await waitFor(() => expect(save).toHaveBeenCalledWith({ theme: Theme.DARK }));

    await act(async () => {
      acknowledge();
    });

    await waitFor(() => expect(screen.getByTestId("probe__state")).toHaveTextContent("saved"));
    // A theme change must not restart the synchroniser: one read per sign-in, however many choices.
    expect(read).toHaveBeenCalledTimes(1);
  });

  it("restores the previous theme and shows an error when the server refuses the choice", async () => {
    session.userId = "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b";
    read.mockResolvedValue({ theme: Theme.LIGHT, language: null });
    save.mockRejectedValue(new Error("refused"));
    renderWithIntl(tree());
    await waitFor(() => expect(screen.getByTestId("probe__theme")).toHaveTextContent("light"));

    fireEvent.click(screen.getByTestId("probe__dark"));

    await waitFor(() => expect(screen.getByTestId("probe__state")).toHaveTextContent("failed"));
    expect(screen.getByTestId("probe__theme")).toHaveTextContent("light");
    await waitFor(() => expect(document.documentElement).toHaveClass("light"));
    expect(toastError).toHaveBeenCalledExactlyOnceWith(
      "Couldn't confirm that your theme was saved — the previous one was restored",
    );
  });

  it("keeps the cached theme and stays quiet when the stored one cannot be read", async () => {
    localStorage.setItem(THEME_STORAGE_KEY, Theme.DARK);
    session.userId = "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b";
    read.mockRejectedValue(new Error("unreachable"));

    renderWithIntl(tree());

    await waitFor(() => expect(telemetryWarn).toHaveBeenCalledTimes(1));
    expect(screen.getByTestId("probe__theme")).toHaveTextContent("dark");
    expect(toastError).not.toHaveBeenCalled();
  });
});

describe("<UserPreferencesProvider> and the language of the page", () => {
  const ADA = "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b";

  function LanguageProbe() {
    const remember = useLanguagePreference();
    return (
      <button type="button" data-testid="probe__english" onClick={() => remember(Locale.EN)}>
        english
      </button>
    );
  }

  function languageTree(locale: Locale) {
    return (
      <NextIntlClientProvider locale={locale} messages={CATALOGUES[locale]} timeZone="UTC">
        <ThemeProvider storageKey={THEME_STORAGE_KEY}>
          <UserPreferencesProvider>
            <input aria-label="Draft" defaultValue="" />
            <LanguageProbe />
          </UserPreferencesProvider>
        </ThemeProvider>
      </NextIntlClientProvider>
    );
  }

  afterEach(() => {
    removeCookieJar();
    vi.restoreAllMocks();
  });

  it("puts the page in the stored language with one read, one refresh, and what was typed kept", async () => {
    installCookieJar();
    session.userId = ADA;
    read.mockResolvedValue({ theme: Theme.DARK, language: Locale.ES });
    const { rerender } = render(languageTree(Locale.EN));
    fireEvent.change(screen.getByLabelText("Draft"), { target: { value: "half a thought" } });

    await waitFor(() => expect(router.refresh).toHaveBeenCalledOnce());
    expect(document.cookie).toBe("erpify-locale=es");

    // The page the refresh brings: same provider, new language. It must not start over.
    rerender(languageTree(Locale.ES));
    await act(async () => undefined);
    expect(read).toHaveBeenCalledTimes(1);
    expect(router.refresh).toHaveBeenCalledOnce();
    expect(save).not.toHaveBeenCalled();
    expect(screen.getByLabelText("Draft")).toHaveValue("half a thought");
  });

  it("gives a browser that lost its cookie the stored language back without a refresh", async () => {
    installCookieJar();
    session.userId = ADA;
    read.mockResolvedValue({ theme: null, language: Locale.ES });

    render(languageTree(Locale.ES));

    await waitFor(() => expect(document.cookie).toBe("erpify-locale=es"));
    expect(router.refresh).not.toHaveBeenCalled();
  });

  it("does not refresh for a browser that refuses the cookie, where it would change nothing", async () => {
    const { write } = installCookieJar({ blocked: true });
    session.userId = ADA;
    read.mockResolvedValue({ theme: null, language: Locale.ES });

    render(languageTree(Locale.EN));

    await waitFor(() => expect(write).toHaveBeenCalled());
    expect(router.refresh).not.toHaveBeenCalled();
  });

  it("does not refresh offline, where a failed one would reload the page", async () => {
    installCookieJar();
    vi.spyOn(navigator, "onLine", "get").mockReturnValue(false);
    session.userId = ADA;
    read.mockResolvedValue({ theme: null, language: Locale.ES });

    render(languageTree(Locale.EN));

    await waitFor(() => expect(document.cookie).toBe("erpify-locale=es"));
    expect(router.refresh).not.toHaveBeenCalled();
  });

  it.each([Locale.EN, Locale.ES])(
    "says the account does not have the choice, and leaves the page in it (%s)",
    async (locale) => {
      installCookieJar({ held: "erpify-locale=en" });
      session.userId = ADA;
      read.mockResolvedValue({ theme: null, language: null });
      save.mockRejectedValue(new Error("refused"));
      render(languageTree(locale));

      fireEvent.click(screen.getByTestId("probe__english"));

      await waitFor(() =>
        expect(toastError).toHaveBeenCalledExactlyOnceWith(
          CATALOGUES[locale].preferences.language.saveFailed,
          expect.anything(),
        ),
      );
      expect(save).toHaveBeenCalledExactlyOnceWith({ language: Locale.EN });
      expect(document.cookie).toBe("erpify-locale=en");
      expect(router.refresh).not.toHaveBeenCalled();
    },
  );

  it("keeps the language of the browser when the person signs out", async () => {
    const { write } = installCookieJar();
    session.userId = ADA;
    read.mockResolvedValue({ theme: null, language: Locale.ES });
    const { rerender } = render(languageTree(Locale.ES));
    await waitFor(() => expect(write).toHaveBeenCalledOnce());

    session.userId = null;
    rerender(languageTree(Locale.ES));

    expect(document.cookie).toBe("erpify-locale=es");
    expect(write).toHaveBeenCalledOnce();
  });

  it("reports a failed read once for both preferences and changes nothing", async () => {
    installCookieJar({ held: "erpify-locale=en" });
    session.userId = ADA;
    read.mockRejectedValue(new Error("unreachable"));

    render(languageTree(Locale.EN));

    await waitFor(() => expect(telemetryWarn).toHaveBeenCalledOnce());
    expect(document.cookie).toBe("erpify-locale=en");
    expect(router.refresh).not.toHaveBeenCalled();
  });
});
