"use client";

import { createContext } from "react";
import type { Theme } from "@/context/shared/theme/domain/Theme";
import type { ThemeSaveState } from "../../application/ThemePreferenceSync";

/** A theme, or how to get one from the theme shown at the moment the choice is made. */
export type ThemeChoice = Theme | ((current: Theme) => Theme);

export interface ThemePreferenceContextValue {
  choose: (next: ThemeChoice) => void;
  state: ThemeSaveState;
}

export const ThemePreferenceContext = createContext<ThemePreferenceContextValue | null>(null);
