"use client";

import { useCallback, useContext, useEffect, useRef } from "react";
import { useTheme } from "next-themes";
import { isTheme, Theme } from "@/context/shared/theme/domain/Theme";
import { ThemeSaveState } from "./ThemePreferenceSync";
import {
  ThemePreferenceContext,
  type ThemeChoice,
} from "../infrastructure/ui/ThemePreferenceContext";

export interface ThemePreference {
  /** The theme chosen on this device; `system` while it is unknown. */
  theme: Theme;
  /**
   * Applies the theme at once and, for a signed-in person, stores it on the server. Hand it a
   * function to derive the theme from the one shown at that moment, which is what a control that
   * cycles needs: two clicks in one tick must not both start from the last render.
   */
  choose: (next: ThemeChoice) => void;
  state: ThemeSaveState;
}

/**
 * The one way a control changes the theme. Outside a `<UserPreferencesProvider>` (an error
 * boundary above the root layout, an isolated render) the choice is applied on the device only.
 */
export function useThemePreference(): ThemePreference {
  const { theme: applied, setTheme } = useTheme();
  const shared = useContext(ThemePreferenceContext);
  const theme = isTheme(applied) ? applied : Theme.SYSTEM;

  // `next-themes` resolves an updater against the theme of the last render, so the theme a choice
  // starts from is tracked here for the device-only path.
  const latest = useRef(theme);
  useEffect(() => {
    latest.current = theme;
  }, [theme]);

  const chooseOnDevice = useCallback(
    (next: ThemeChoice) => {
      const chosen = typeof next === "function" ? next(latest.current) : next;
      latest.current = chosen;
      setTheme(chosen);
    },
    [setTheme],
  );

  return {
    theme,
    choose: shared?.choose ?? chooseOnDevice,
    state: shared?.state ?? ThemeSaveState.IDLE,
  };
}
