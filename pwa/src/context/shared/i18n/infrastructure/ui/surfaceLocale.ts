"use client";

import { createContext, useContext } from "react";
import { useLocale } from "next-intl";
import type { Locale } from "../../domain/Locale";

/** The language a surface declares for what it holds; `null` where none does. */
export const SurfaceLocale = createContext<Locale | null>(null);

/** The language of the words around the caller: the one its surface declares, else the reader's. */
export function useSurfaceLocale(): Locale {
  const reader = useLocale();
  return useContext(SurfaceLocale) ?? reader;
}
