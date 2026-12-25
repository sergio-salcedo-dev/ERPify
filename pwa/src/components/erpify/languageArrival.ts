import type { Locale } from "@/context/shared/i18n/domain/Locale";

/**
 * The language a switcher asked for and the page has not received yet. Held outside any component because
 * the switcher that was pressed may be gone when it arrives: a drawer closes, a navigation replaces the
 * page. Written from event handlers and effects only, so it never exists on the server.
 */
let awaited: Locale | null = null;

/** Wait for `locale`, or for nothing when a later choice cancels the wait. */
export function awaitLanguage(locale: Locale | null): void {
  awaited = locale;
}

/** Whether `current` is the language awaited. It answers `true` once, so one of several switchers says it. */
export function takeArrival(current: Locale): boolean {
  if (awaited !== current) return false;
  awaited = null;
  return true;
}
