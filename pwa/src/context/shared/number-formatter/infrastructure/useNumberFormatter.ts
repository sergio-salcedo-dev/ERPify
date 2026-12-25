"use client";

import { Locale } from "@/context/shared/i18n/domain/Locale";
import { useSurfaceLocale } from "@/context/shared/i18n/infrastructure/ui/SurfaceLanguage";
import type { NumberFormatter } from "../domain/NumberFormatter";
import { IntlNumberFormatter } from "./IntlNumberFormatter";

const FORMATTERS: Record<Locale, NumberFormatter> = {
  [Locale.EN]: new IntlNumberFormatter(Locale.EN),
  [Locale.ES]: new IntlNumberFormatter(Locale.ES),
};

/** The number formatter of the language the surrounding words are in. */
export function useNumberFormatter(): NumberFormatter {
  return FORMATTERS[useSurfaceLocale()];
}
