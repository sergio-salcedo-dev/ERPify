import type { ReactNode } from "react";
import { renderToStaticMarkup } from "react-dom/server";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

let cookie: string | undefined;
let acceptLanguage: string | null;
/** The messages the layout gave the browser's provider; `undefined` would inherit every one. */
let handed: Record<string, unknown> | undefined;

vi.mock("next/headers", () => ({
  cookies: async () => ({
    get: (name: string) =>
      name === "erpify-locale" && cookie !== undefined ? { name, value: cookie } : undefined,
  }),
  headers: async () => ({
    get: (name: string) => (name === "accept-language" ? acceptLanguage : null),
  }),
}));

// `getLocale` answers what the request configuration resolved, so the assertion below spans the whole
// path from the request's cookie and header to the attribute, not a value the test chose.
vi.mock("next-intl/server", async () => {
  const getRequestConfig = (resolve: unknown) => resolve;
  return {
    getRequestConfig,
    getLocale: async () => {
      const { default: resolve } = await import("@/context/shared/i18n/infrastructure/request");
      return (await (resolve as unknown as (params: object) => Promise<{ locale: string }>)({}))
        .locale;
    },
  };
});

vi.mock("next-intl", () => ({
  NextIntlClientProvider: ({
    children,
    messages,
  }: {
    children: ReactNode;
    messages?: Record<string, unknown>;
  }) => {
    handed = messages;
    return <>{children}</>;
  },
}));
vi.mock("@/context/shared/i18n/infrastructure/ui/LocaleTabSync", () => ({
  LocaleTabSync: () => <i data-testid="locale-tab-sync" />,
}));
vi.mock("next/font/google", () => ({
  Geist: () => ({ variable: "font-sans-stub" }),
  Geist_Mono: () => ({ variable: "font-mono-stub" }),
}));
vi.mock("next/script", () => ({ default: () => null }));
vi.mock("@/app/globals.css", () => ({}));
vi.mock("@/context/shared/dev-tools/infrastructure/frankenphpHotReload", () => ({
  fetchFrankenPhpHotReloadSubscribeUrl: async () => null,
}));
vi.mock("@/context/shared/dev-tools/domain/isDevToolsAvailable", () => ({
  isDevToolsAvailable: () => false,
}));
vi.mock("@/context/shared/theme/infrastructure/ThemeProvider", () => ({
  ThemeProvider: ({ children }: { children: ReactNode }) => <>{children}</>,
}));
vi.mock("@/context/shared/preferences/infrastructure/ui/UserPreferencesProvider", () => ({
  UserPreferencesProvider: ({ children }: { children: ReactNode }) => <>{children}</>,
}));
vi.mock("@/context/shared/access/infrastructure/ui", () => ({
  AuthProvider: ({ children }: { children: ReactNode }) => <>{children}</>,
}));
vi.mock("@/context/shared/notification/infrastructure/Toast/SonnerToaster", () => ({
  SonnerToaster: () => null,
}));

import RootLayout from "@/app/layout";
import { Locale } from "@/context/shared/i18n/domain/Locale";
import { browserMessages } from "@/context/shared/i18n/infrastructure/browserMessages";

async function documentFor(): Promise<string> {
  return renderToStaticMarkup(await RootLayout({ children: <main>page</main> }));
}

beforeEach(() => {
  cookie = undefined;
  acceptLanguage = null;
  vi.stubEnv("APP_DEFAULT_LOCALE", "");
});

afterEach(() => {
  vi.unstubAllEnvs();
});

describe("the document declares the language it speaks", () => {
  it.each([
    ["the cookie asks for Spanish", "es", null, "es"],
    ["the cookie asks for English", "en", "es", "en"],
    ["the browser asks for Spanish", undefined, "es-ES,es;q=0.9", "es"],
    ["the browser asks for English", undefined, "en-US,en;q=0.9", "en"],
    ["nothing asks for a language", undefined, null, "es"],
    ["the cookie holds markup", '"><script>', "en", "en"],
  ])("when %s", async (_case, cookieValue, header, expected) => {
    cookie = cookieValue;
    acceptLanguage = header;

    const html = await documentFor();

    expect(html.startsWith(`<html lang="${expected}"`)).toBe(true);
    expect(html.match(/lang="/g)).toHaveLength(1);
  });

  it("hands the browser the words of that language, without the long texts only the server reads", async () => {
    cookie = "es";
    await documentFor();

    expect(handed).toEqual(browserMessages(Locale.ES));
    expect(handed).not.toHaveProperty("roadmap");
  });

  it("keeps every tab in step with the language chosen in another one", async () => {
    expect(await documentFor()).toContain('data-testid="locale-tab-sync"');
  });
});
