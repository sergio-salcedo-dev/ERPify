"use client";

import { useContext } from "react";
import type { Locale } from "@/context/shared/i18n/domain/Locale";
import { LanguagePreferenceContext } from "../infrastructure/ui/LanguagePreferenceContext";

const onThisBrowserOnly = (): void => undefined;

/**
 * Hands over the way to tell the person's preferences that a language was chosen, once this browser
 * holds it. Outside a `<UserPreferencesProvider>` (an error boundary above the root layout, an
 * isolated render) the choice stays on the browser only.
 */
export function useLanguagePreference(): (language: Locale) => void {
  return useContext(LanguagePreferenceContext) ?? onThisBrowserOnly;
}
