import { act, fireEvent, render, screen, within } from "@testing-library/react";
import { NextIntlClientProvider } from "next-intl";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { LanguageSwitcher } from "@/components/erpify";
import { resetAnnouncer } from "@/components/erpify/liveAnnouncer";
import { Locale } from "@/context/shared/i18n/domain/Locale";
import { CATALOGUES } from "@/context/shared/i18n/infrastructure/catalogues";

const router = { refresh: vi.fn(), push: vi.fn(), replace: vi.fn() };
vi.mock("next/navigation", () => ({ useRouter: () => router }));

const write = vi.fn<(cookie: string) => void>();

/** The page as the server renders it in `locale`, holding two switchers as the back office can. */
function page(locale: Locale) {
  return (
    <NextIntlClientProvider locale={locale} messages={CATALOGUES[locale]} timeZone="UTC">
      <input aria-label="Draft" defaultValue="" />
      <LanguageSwitcher testId="first" />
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
  Object.defineProperty(document, "cookie", { configurable: true, get: () => "", set: write });
});

afterEach(() => {
  resetAnnouncer();
  Reflect.deleteProperty(document, "cookie");
  vi.useRealTimers();
});

describe("LanguageSwitcher", () => {
  it("offers each language under its own name, and says which one is current", () => {
    render(page(Locale.ES));

    const group = within(screen.getByTestId("first"));
    expect(screen.getByTestId("first")).toHaveAccessibleName("Idioma");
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

  it("does nothing for the language already spoken", () => {
    render(page(Locale.ES));
    fireEvent.click(screen.getByTestId("first--es"));

    expect(write).not.toHaveBeenCalled();
    expect(router.refresh).not.toHaveBeenCalled();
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
