"use client";

import { useEffect } from "react";
import { usePathname, useRouter, useSearchParams } from "next/navigation";
import { useLocale } from "next-intl";
import { readLocaleCookie } from "../localeCookie";

/**
 * Brings a tab up to date with the language chosen in another one, when the reader comes back to it. The
 * cookie is shared by every tab while a layout already on screen is kept across navigations, so without
 * this the next page would arrive in the new language inside a shell still in the old one.
 *
 * The same check runs when the page changes, or only its query. A navigation started while a refresh is in flight makes the
 * framework drop that refresh, and the new page would arrive in the new language inside the old shell.
 *
 * It reads the query, so it is mounted inside a `<Suspense>` boundary of its own.
 *
 * Offline it does nothing: a refresh that fails makes the framework reload the page, and what was typed
 * would go with it.
 */
export function LocaleTabSync() {
  const router = useRouter();
  const current = useLocale();
  const pathname = usePathname();
  const query = useSearchParams().toString();

  useEffect(() => {
    const sync = (): void => {
      if (document.visibilityState !== "visible" || !navigator.onLine) return;
      const chosen = readLocaleCookie();
      if (chosen !== null && chosen !== current) router.refresh();
    };
    sync();
    document.addEventListener("visibilitychange", sync);
    globalThis.addEventListener("focus", sync);
    return () => {
      document.removeEventListener("visibilitychange", sync);
      globalThis.removeEventListener("focus", sync);
    };
  }, [current, pathname, query, router]);

  return null;
}
