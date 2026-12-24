"use client";

import { createContext } from "react";
import type { Theme } from "@/context/shared/theme/domain/Theme";
import type { ThemeSaveState } from "../../application/ThemePreferenceSync";

export interface ThemePreferenceContextValue {
  choose: (next: Theme) => void;
  state: ThemeSaveState;
}

export const ThemePreferenceContext = createContext<ThemePreferenceContextValue | null>(null);
