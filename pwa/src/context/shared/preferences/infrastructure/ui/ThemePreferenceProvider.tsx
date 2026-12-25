"use client";

import { useCallback, useEffect, useMemo, useRef, useState, type ReactNode } from "react";
import { useTranslations } from "next-intl";
import { useTheme } from "next-themes";
import { container } from "@/context/shared/dependency-injection/infrastructure/Container";
import { useSession } from "@/context/shared/access/application/useSession";
import { toastNotifier } from "@/context/shared/notification/infrastructure/Toast";
import { telemetry } from "@/context/shared/observability/infrastructure";
import { apiScope } from "@/context/shared/observability/domain/TelemetryScope";
import { isTheme, Theme } from "@/context/shared/theme/domain/Theme";
import { ThemePreferenceSync, ThemeSaveState } from "../../application/ThemePreferenceSync";
import {
  USER_PREFERENCES_REPOSITORY_KEY,
  type UserPreferencesRepository,
} from "../../domain/UserPreferencesRepository";
import { ThemePreferenceContext, type ThemeChoice } from "./ThemePreferenceContext";

/**
 * Binds the theme applied by `next-themes` to the preference the server holds for the signed-in
 * person. Mounted once, inside both the theme provider and the auth provider: it reads the server
 * value when somebody signs in and is the single writer of a choice, wherever the control is.
 *
 * `next-themes` keeps writing the applied theme to localStorage, which is what lets its inline
 * script paint the right theme before the first request of the next visit has answered.
 */
export function ThemePreferenceProvider({ children }: Readonly<{ children: ReactNode }>) {
  const t = useTranslations("preferences");
  const { theme, setTheme } = useTheme();
  const { session } = useSession();
  const userId = session?.user.id ?? null;
  const [state, setState] = useState<ThemeSaveState>(ThemeSaveState.IDLE);

  const [sync] = useState(
    () =>
      new ThemePreferenceSync({
        repository: () => container.get<UserPreferencesRepository>(USER_PREFERENCES_REPOSITORY_KEY),
        onState: setState,
        onReadFailure: (cause) => {
          telemetry.warn(
            "Could not read the stored theme preference, or store the one of this device",
            {
              scope: apiScope("theme-preference"),
              cause,
            },
          );
        },
      }),
  );

  // `next-themes` hands out a new `setTheme` whenever the theme changes, and the synchroniser
  // outlives each of them. Declared before the effect that starts it, so the first read already
  // has a setter to apply its answer with.
  const applied = useRef<Theme>(Theme.SYSTEM);
  useEffect(() => {
    sync.applyWith(setTheme);
    applied.current = isTheme(theme) ? theme : Theme.SYSTEM;
  }, [sync, setTheme, theme]);

  useEffect(() => {
    sync.reportSaveFailureWith(() => toastNotifier.error(t("theme.saveFailed")));
  }, [sync, t]);

  useEffect(() => {
    if (userId === null) return;
    void sync.start(applied.current);
    return () => sync.stop();
  }, [sync, userId]);

  const choose = useCallback(
    (next: ThemeChoice) => {
      // Read and advanced here, not at the next render: two choices in one tick each start from
      // the one before.
      const current = applied.current;
      const chosen = typeof next === "function" ? next(current) : next;
      applied.current = chosen;
      void sync.choose(chosen, current);
    },
    [sync],
  );

  const value = useMemo(() => ({ choose, state }), [choose, state]);

  return (
    <ThemePreferenceContext.Provider value={value}>{children}</ThemePreferenceContext.Provider>
  );
}
