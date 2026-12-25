"use client";

import { createContext, useContext, type ComponentPropsWithRef, type ElementType } from "react";
import { useLocale } from "next-intl";
import type { Locale } from "../../domain/Locale";

const SurfaceLocale = createContext<Locale | null>(null);

type SurfaceLanguageProps<Element extends ElementType> = {
  /** The language the words inside are written in, whatever the reader's. */
  lang: Locale;
  /** The element or component that carries the declaration; a `div` unless said otherwise. */
  as?: Element;
} & Omit<ComponentPropsWithRef<Element>, "lang" | "as">;

/**
 * A part of the page written in one language whatever the reader's. It declares that language to assistive
 * technology (`lang`) and to the formatters below it in one statement, so a date can never read in a
 * language its sentence does not, and deleting the wrapper moves both at once.
 *
 * The declaration travels by React context, so a dialog or a sheet opened from inside formats alike even
 * though its portal is outside the element.
 */
export function SurfaceLanguage<Element extends ElementType = "div">({
  lang,
  as,
  ...props
}: Readonly<SurfaceLanguageProps<Element>>) {
  const Root: ElementType = as ?? "div";
  return (
    <SurfaceLocale value={lang}>
      <Root lang={lang} {...props} />
    </SurfaceLocale>
  );
}

/** The language of the words around the caller: the one its surface declares, else the reader's. */
export function useSurfaceLocale(): Locale {
  const reader = useLocale();
  return useContext(SurfaceLocale) ?? reader;
}
