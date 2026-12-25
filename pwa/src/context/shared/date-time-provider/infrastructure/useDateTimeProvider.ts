"use client";

import { Locale } from "@/context/shared/i18n/domain/Locale";
import { useSurfaceLocale } from "@/context/shared/i18n/infrastructure/ui/SurfaceLanguage";
import type { DateTimeProvider } from "../domain/DateTimeProvider";
import { DateFnsDateTimeProvider } from "./DateFnsDateTimeProvider";

const PROVIDERS: Record<Locale, DateTimeProvider> = {
  [Locale.EN]: new DateFnsDateTimeProvider(Locale.EN),
  [Locale.ES]: new DateFnsDateTimeProvider(Locale.ES),
};

/** The date-time provider that writes dates in the language the surrounding words are in. */
export function useDateTimeProvider(): DateTimeProvider {
  return PROVIDERS[useSurfaceLocale()];
}
