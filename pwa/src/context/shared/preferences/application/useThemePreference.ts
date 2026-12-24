"use client";

import { useContext } from "react";
import { useTheme } from "next-themes";
import { isTheme, Theme } from "@/context/shared/theme/domain/Theme";
import { ThemeSaveState } from "./ThemePreferenceSync";
import { ThemePreferenceContext } from "../infrastructure/ui/ThemePreferenceContext";

export interface ThemePreference {
  /** The theme chosen on this device; `system` while it is unknown. */
  theme: Theme;
  /** Applies the theme at once and, for a signed-in person, stores it on the server. */
  choose: (next: Theme) => void;
  state: ThemeSaveState;
}

/**
 * The one way a control changes the theme. Outside a `<ThemePreferenceProvider>` (an error
 * boundary above the root layout, an isolated render) the choice is applied on the device only.
 */
export function useThemePreference(): ThemePreference {
  const { theme, setTheme } = useTheme();
  const shared = useContext(ThemePreferenceContext);

  return {
    theme: isTheme(theme) ? theme : Theme.SYSTEM,
    choose: shared?.choose ?? setTheme,
    state: shared?.state ?? ThemeSaveState.IDLE,
  };
}
