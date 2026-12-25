"use client";

import { useMemo, type ComponentPropsWithRef, type ElementType, type ReactNode } from "react";
import { PrimitiveCopyContext } from "@/components/ui/primitive-copy";
import type { Locale } from "../../domain/Locale";
import { SurfaceLocale } from "./surfaceLocale";
import { useSurfaceTranslations } from "./useSurfaceTranslations";

type SurfaceLanguageProps<Element extends ElementType> = {
  /** The language the words inside are written in, whatever the reader's. */
  lang: Locale;
  /** The element or component that carries the declaration; a `div` unless said otherwise. */
  as?: Element;
} & Omit<ComponentPropsWithRef<Element>, "lang" | "as">;

/**
 * A part of the page written in one language whatever the reader's. It declares that language to assistive
 * technology (`lang`), to the formatters below it and to the copy shared pieces own, in one statement: a date
 * or a button can never read in a language its sentence does not, and deleting the wrapper moves them all.
 *
 * The declaration travels by React context, so a dialog or a sheet opened from inside reads alike, and
 * declares the same `lang`, even though its portal is outside the element.
 */
export function SurfaceLanguage<Element extends ElementType = "div">({
  lang,
  as,
  ...props
}: Readonly<SurfaceLanguageProps<Element>>) {
  const Root: ElementType = as ?? "div";
  return (
    <SurfaceLocale value={lang}>
      <PrimitiveCopy lang={lang}>
        <Root lang={lang} {...props} />
      </PrimitiveCopy>
    </SurfaceLocale>
  );
}

/** Hands the UI primitives, which know nothing of surfaces, the words and the language of this one. */
function PrimitiveCopy({ lang, children }: Readonly<{ lang: Locale; children: ReactNode }>) {
  const t = useSurfaceTranslations("components");
  const copy = useMemo(
    () => ({ lang, close: t("primitives.close"), togglePassword: t("primitives.togglePassword") }),
    [lang, t],
  );
  return <PrimitiveCopyContext value={copy}>{children}</PrimitiveCopyContext>;
}
