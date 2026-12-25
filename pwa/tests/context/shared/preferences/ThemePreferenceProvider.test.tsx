import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, fireEvent, screen, waitFor } from "@testing-library/react";
import { ThemeProvider } from "next-themes";

const read = vi.fn();
const replace = vi.fn();
vi.mock("@/context/shared/dependency-injection/infrastructure/Container", () => ({
  container: {
    get: () => ({
      read: (...args: unknown[]) => read(...args),
      replace: (...args: unknown[]) => replace(...args),
    }),
  },
}));

const session = vi.hoisted(() => ({ userId: null as string | null }));
vi.mock("@/context/shared/access/application/useSession", () => ({
  useSession: () => ({
    session: session.userId === null ? null : { user: { id: session.userId } },
  }),
}));

const toastError = vi.fn();
vi.mock("@/context/shared/notification/infrastructure/Toast", () => ({
  toastNotifier: { error: (...args: unknown[]) => toastError(...args) },
}));

const telemetryWarn = vi.fn();
vi.mock("@/context/shared/observability/infrastructure", () => ({
  telemetry: { warn: (...args: unknown[]) => telemetryWarn(...args) },
}));

import { ThemePreferenceProvider } from "@/context/shared/preferences/infrastructure/ui/ThemePreferenceProvider";
import { useThemePreference } from "@/context/shared/preferences/application/useThemePreference";
import { Theme, THEME_STORAGE_KEY } from "@/context/shared/theme/domain/Theme";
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
      <ThemePreferenceProvider>
        <Probe />
      </ThemePreferenceProvider>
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

describe("<ThemePreferenceProvider>", () => {
  it("asks the server nothing while nobody is signed in, and still applies a choice", async () => {
    renderWithIntl(tree());

    fireEvent.click(screen.getByTestId("probe__dark"));

    await waitFor(() => expect(screen.getByTestId("probe__theme")).toHaveTextContent("dark"));
    expect(read).not.toHaveBeenCalled();
    expect(replace).not.toHaveBeenCalled();
    expect(screen.getByTestId("probe__state")).toHaveTextContent("idle");
  });

  it("applies the theme the server holds once somebody is signed in, over the cached one", async () => {
    localStorage.setItem(THEME_STORAGE_KEY, Theme.LIGHT);
    session.userId = "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b";
    read.mockResolvedValue({ theme: Theme.DARK });

    renderWithIntl(tree());

    await waitFor(() => expect(screen.getByTestId("probe__theme")).toHaveTextContent("dark"));
    expect(read).toHaveBeenCalledTimes(1);
    await waitFor(() => expect(document.documentElement).toHaveClass("dark"));
    // The cache next-themes paints from on the next visit now agrees with the server.
    expect(localStorage.getItem(THEME_STORAGE_KEY)).toBe(Theme.DARK);
  });

  it("keeps the device theme of a person who never chose and stores it for them", async () => {
    localStorage.setItem(THEME_STORAGE_KEY, Theme.DARK);
    session.userId = "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b";
    read.mockResolvedValue(null);
    replace.mockResolvedValue({ theme: Theme.DARK });

    renderWithIntl(tree());

    await waitFor(() => expect(replace).toHaveBeenCalledExactlyOnceWith({ theme: Theme.DARK }));
    expect(screen.getByTestId("probe__theme")).toHaveTextContent("dark");
    await waitFor(() => expect(document.documentElement).toHaveClass("dark"));
    expect(toastError).not.toHaveBeenCalled();
  });

  it("stores nothing for a person who never chose on a device that never chose either", async () => {
    session.userId = "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b";
    read.mockResolvedValue(null);

    renderWithIntl(tree());

    await waitFor(() => expect(read).toHaveBeenCalledTimes(1));
    expect(replace).not.toHaveBeenCalled();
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
    read.mockResolvedValueOnce({ theme: Theme.DARK }).mockResolvedValueOnce({ theme: Theme.LIGHT });
    const view = renderWithIntl(tree());
    await waitFor(() => expect(screen.getByTestId("probe__theme")).toHaveTextContent("dark"));

    session.userId = "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5c";
    view.rerender(tree());

    await waitFor(() => expect(screen.getByTestId("probe__theme")).toHaveTextContent("light"));
    expect(read).toHaveBeenCalledTimes(2);
  });

  it("applies a choice at once, stores it and reports it saved", async () => {
    session.userId = "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b";
    read.mockResolvedValue({ theme: Theme.LIGHT });
    let acknowledge: (value: { theme: Theme }) => void = () => undefined;
    replace.mockReturnValue(
      new Promise((resolve) => {
        acknowledge = resolve;
      }),
    );
    renderWithIntl(tree());
    await waitFor(() => expect(screen.getByTestId("probe__theme")).toHaveTextContent("light"));

    fireEvent.click(screen.getByTestId("probe__dark"));

    await waitFor(() => expect(screen.getByTestId("probe__theme")).toHaveTextContent("dark"));
    expect(screen.getByTestId("probe__state")).toHaveTextContent("saving");
    await waitFor(() => expect(replace).toHaveBeenCalledWith({ theme: Theme.DARK }));

    await act(async () => {
      acknowledge({ theme: Theme.DARK });
    });

    await waitFor(() => expect(screen.getByTestId("probe__state")).toHaveTextContent("saved"));
    // A theme change must not restart the synchroniser: one read per sign-in, however many choices.
    expect(read).toHaveBeenCalledTimes(1);
  });

  it("restores the previous theme and shows an error when the server refuses the choice", async () => {
    session.userId = "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b";
    read.mockResolvedValue({ theme: Theme.LIGHT });
    replace.mockRejectedValue(new Error("refused"));
    renderWithIntl(tree());
    await waitFor(() => expect(screen.getByTestId("probe__theme")).toHaveTextContent("light"));

    fireEvent.click(screen.getByTestId("probe__dark"));

    await waitFor(() => expect(screen.getByTestId("probe__state")).toHaveTextContent("failed"));
    expect(screen.getByTestId("probe__theme")).toHaveTextContent("light");
    await waitFor(() => expect(document.documentElement).toHaveClass("light"));
    expect(toastError).toHaveBeenCalledExactlyOnceWith(
      "Couldn't save your theme — the previous one was restored",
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
