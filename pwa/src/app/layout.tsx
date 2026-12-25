import { Suspense } from "react";
import "reflect-metadata";
import type { Metadata } from "next";
import "./globals.css";
import { Geist, Geist_Mono } from "next/font/google";
import { fetchFrankenPhpHotReloadSubscribeUrl } from "@/context/shared/dev-tools/infrastructure/frankenphpHotReload";
import { cn } from "@/components/cn";
import { ThemeProvider } from "@/context/shared/theme/infrastructure/ThemeProvider";
import { Theme, THEME_STORAGE_KEY } from "@/context/shared/theme/domain/Theme";
import { UserPreferencesProvider } from "@/context/shared/preferences/infrastructure/ui/UserPreferencesProvider";
import { SonnerToaster } from "@/context/shared/notification/infrastructure/Toast/SonnerToaster";
import { AuthProvider } from "@/context/shared/access/infrastructure/ui";
import { isDevToolsAvailable } from "@/context/shared/dev-tools/domain/isDevToolsAvailable";
import { isAutomatedTestRequest } from "@/context/shared/dev-tools/infrastructure/isAutomatedTestRequest";
import { SymfonyDebugToolbar } from "@/context/shared/dev-tools/infrastructure/ui/SymfonyDebugToolbar";
import { LocaleTabSync } from "@/context/shared/i18n/infrastructure/ui/LocaleTabSync";
import { headers } from "next/headers";
import { NextIntlClientProvider } from "next-intl";
import { browserMessages } from "@/context/shared/i18n/infrastructure/browserMessages";
import { getLocale, getTranslations } from "next-intl/server";
import Script from "next/script";

const geistSans = Geist({
  subsets: ["latin"],
  variable: "--font-sans",
  preload: false,
});

const geistMono = Geist_Mono({
  subsets: ["latin"],
  variable: "--font-mono",
  preload: false,
});

export async function generateMetadata(): Promise<Metadata> {
  const t = await getTranslations("routes");
  return {
    title: t("site.title"),
    description: t("site.description"),
    icons: {
      icon: "/favicon.ico",
    },
  };
}

export default async function RootLayout({ children }: Readonly<{ children: React.ReactNode }>) {
  const locale = await getLocale();
  // Reading the request headers opts every page into per-request rendering, which the
  // CSP nonce requires: `proxy.ts` mints it per request and Next stamps it onto its own
  // scripts only while rendering one. Static prerendering has no request to read it from.
  const nonce = (await headers()).get("x-nonce") ?? undefined;
  const frankenHotReloadUrl = await fetchFrankenPhpHotReloadSubscribeUrl();
  // Skip the dev toolbar under Playwright: its injected profiler DOM (the AJAX
  // panel grows a row per /api call) otherwise pollutes document-wide e2e
  // locators. `&&` short-circuits in prod so `headers()` is never read there.
  const showDebugToolbar = isDevToolsAvailable() && !(await isAutomatedTestRequest());

  return (
    <html
      lang={locale}
      className={cn("font-sans", geistSans.variable, geistMono.variable)}
      suppressHydrationWarning
    >
      <head>
        {frankenHotReloadUrl ? (
          <>
            <meta name="frankenphp-hot-reload:url" content={frankenHotReloadUrl} />
            <Script src="https://cdn.jsdelivr.net/npm/idiomorph" strategy="afterInteractive" />
            <Script
              type="module"
              src="https://cdn.jsdelivr.net/npm/frankenphp-hot-reload/+esm"
              strategy="afterInteractive"
            />
          </>
        ) : null}
      </head>
      <body suppressHydrationWarning>
        <ThemeProvider
          attribute="class"
          defaultTheme={Theme.SYSTEM}
          enableSystem
          nonce={nonce}
          storageKey={THEME_STORAGE_KEY}
          disableTransitionOnChange
        >
          {/* The toast viewport is global infrastructure, a sibling of AuthProvider so it
              never unmounts with the guarded subtree — including under <SessionExpiryCurtain>,
              which clears any stale toast itself (`dismissAll()`) the instant it engages,
              rather than relying on an incidental unmount to hide one. */}
          <NextIntlClientProvider messages={browserMessages(locale)}>
            <Suspense>
              <LocaleTabSync />
            </Suspense>
            <AuthProvider>
              <UserPreferencesProvider>{children}</UserPreferencesProvider>
            </AuthProvider>
            <SonnerToaster />
          </NextIntlClientProvider>
          {showDebugToolbar ? <SymfonyDebugToolbar /> : null}
        </ThemeProvider>
      </body>
    </html>
  );
}
