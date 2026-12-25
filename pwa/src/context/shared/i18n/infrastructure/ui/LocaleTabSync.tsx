"use client";

import { useEffect } from "react";
import { useRouter } from "next/navigation";
import { useLocale } from "next-intl";
import { readLocaleCookie } from "../localeCookie";

/**
 * Brings a tab up to date with the language chosen in another one, when the reader comes back to it. The
 * cookie is shared by every tab while a layout already on screen is kept across navigations, so without
 * this the next page would arrive in the new language inside a shell still in the old one.
 *
 * Offline it does nothing: a refresh that fails makes the framework reload the page, and what was typed
 * would go with it.
 */
export function LocaleTabSync() {
  const router = useRouter();
  const current = useLocale();

  useEffect(() => {
    const sync = (): void => {
      if (document.visibilityState !== "visible" || !navigator.onLine) return;
      const chosen = readLocaleCookie();
      if (chosen !== null && chosen !== current) router.refresh();
    };
    document.addEventListener("visibilitychange", sync);
    globalThis.addEventListener("focus", sync);
    return () => {
      document.removeEventListener("visibilitychange", sync);
      globalThis.removeEventListener("focus", sync);
    };
  }, [current, router]);

  return null;
}
