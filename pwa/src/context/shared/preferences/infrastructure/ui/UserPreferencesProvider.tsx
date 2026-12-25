"use client";

import { useCallback, useEffect, useMemo, useRef, useState, type ReactNode } from "react";
import { useRouter } from "next/navigation";
import { useLocale, useTranslations } from "next-intl";
import { useTheme } from "next-themes";
import { container } from "@/context/shared/dependency-injection/infrastructure/Container";
import { useSession } from "@/context/shared/access/application/useSession";
import { toastNotifier } from "@/context/shared/notification/infrastructure/Toast";
import { telemetry } from "@/context/shared/observability/infrastructure";
import { apiScope } from "@/context/shared/observability/domain/TelemetryScope";
import { isTheme, Theme } from "@/context/shared/theme/domain/Theme";
import type { Locale } from "@/context/shared/i18n/domain/Locale";
import { writeLocaleCookie } from "@/context/shared/i18n/infrastructure/localeCookie";
import { LanguagePreferenceSync } from "../../application/LanguagePreferenceSync";
import { ThemePreferenceSync, ThemeSaveState } from "../../application/ThemePreferenceSync";
import {
  USER_PREFERENCES_REPOSITORY_KEY,
  type UserPreferencesRepository,
} from "../../domain/UserPreferencesRepository";
import { BrowserDeviceLanguage } from "../BrowserDeviceLanguage";
import { BrowserUnclaimedChoice } from "../BrowserUnclaimedChoice";
import { LanguagePreferenceContext } from "./LanguagePreferenceContext";
import { ThemePreferenceContext, type ThemeChoice } from "./ThemePreferenceContext";

const repository = (): UserPreferencesRepository =>
  container.get<UserPreferencesRepository>(USER_PREFERENCES_REPOSITORY_KEY);

/** One message however many choices could not be stored. */
const LANGUAGE_TOAST_ID = "language-preference";

/**
 * Binds what this browser shows to the preferences the server holds for the signed-in person: the
 * theme applied by `next-themes`, and the language the server renders the page in. Mounted once,
 * inside the theme, language and auth providers: it reads the stored preferences when somebody signs
 * in and is the single writer of a choice, wherever the control is.
 *
 * `next-themes` keeps writing the applied theme to localStorage, which is what lets its inline
 * script paint the right theme before the first request of the next visit has answered. The language
 * does the same through its cookie.
 */
export function UserPreferencesProvider({ children }: Readonly<{ children: ReactNode }>) {
  const t = useTranslations("preferences");
  const router = useRouter();
  const pageLanguage = useLocale();
  const { theme, setTheme } = useTheme();
  const { session } = useSession();
  const userId = session?.user.id ?? null;
  const [state, setState] = useState<ThemeSaveState>(ThemeSaveState.IDLE);

  const [themeSync] = useState(
    () =>
      new ThemePreferenceSync({
        repository,
        device: new BrowserUnclaimedChoice("theme"),
        onState: setState,
        onAdoptionFailure: (cause) => {
          telemetry.warn("Could not store the theme of this device for the person who signed in", {
            scope: apiScope("theme-preference"),
            cause,
          });
        },
      }),
  );

  const [languageSync] = useState(
    () =>
      new LanguagePreferenceSync({
        repository,
        device: new BrowserDeviceLanguage(),
        onAdoptionFailure: (cause) => {
          telemetry.warn(
            "Could not store the language of this browser for the person who signed in",
            { scope: apiScope("language-preference"), cause },
          );
        },
      }),
  );

  // `next-themes` hands out a new `setTheme` whenever the theme changes, and the synchroniser
  // outlives each of them. Declared before the effect that starts it, so the first read already
  // has a setter to apply its answer with.
  const applied = useRef<Theme>(Theme.SYSTEM);
  useEffect(() => {
    themeSync.applyWith(setTheme);
    applied.current = isTheme(theme) ? theme : Theme.SYSTEM;
  }, [themeSync, setTheme, theme]);

  useEffect(() => {
    languageSync.showWith((language) => {
      // The cookie is written even when the page already speaks the language: a browser that expires
      // it early gets it back here.
      if (!writeLocaleCookie(language) || language === pageLanguage) return;
      // A refresh that fails reloads the page and loses what was typed. Offline, the tab catches up
      // with the cookie when the reader comes back to it.
      if (navigator.onLine) router.refresh();
    });
  }, [languageSync, pageLanguage, router]);

  useEffect(() => {
    themeSync.reportSaveFailureWith(() => toastNotifier.error(t("theme.saveFailed")));
    languageSync.reportSaveFailureWith(() =>
      toastNotifier.error(t("language.saveFailed"), { id: LANGUAGE_TOAST_ID }),
    );
  }, [themeSync, languageSync, t]);

  useEffect(() => {
    if (userId === null) return;
    const stored = repository().read();
    stored.catch((cause: unknown) => {
      telemetry.warn("Could not read the stored preferences", {
        scope: apiScope("user-preferences"),
        cause,
      });
    });
    void themeSync.start(applied.current, stored);
    void languageSync.start(stored);
    return () => {
      themeSync.stop();
      languageSync.stop();
    };
  }, [themeSync, languageSync, userId]);

  const choose = useCallback(
    (next: ThemeChoice) => {
      // Read and advanced here, not at the next render: two choices in one tick each start from
      // the one before.
      const current = applied.current;
      const chosen = typeof next === "function" ? next(current) : next;
      applied.current = chosen;
      void themeSync.choose(chosen, current);
    },
    [themeSync],
  );
  const chooseLanguage = useCallback(
    (language: Locale) => void languageSync.choose(language),
    [languageSync],
  );

  const value = useMemo(() => ({ choose, state }), [choose, state]);

  return (
    <ThemePreferenceContext.Provider value={value}>
      <LanguagePreferenceContext.Provider value={chooseLanguage}>
        {children}
      </LanguagePreferenceContext.Provider>
    </ThemePreferenceContext.Provider>
  );
}
