"use client";

import { createContext, useContext } from "react";
import { useTranslations } from "next-intl";

/** The words the primitives own, and the language of the surface they are mounted from. */
export interface PrimitiveCopy {
  /** Set where a surface declares its own language; a portalled popup repeats it, being outside that surface. */
  lang?: string;
  close: string;
  togglePassword: string;
}

export const PrimitiveCopyContext = createContext<PrimitiveCopy | null>(null);

/** The copy the surrounding surface provides, else the reader's own language. */
export function usePrimitiveCopy(): PrimitiveCopy {
  const provided = useContext(PrimitiveCopyContext);
  const t = useTranslations("components");
  return (
    provided ?? { close: t("primitives.close"), togglePassword: t("primitives.togglePassword") }
  );
}
