import authEn from "../../../../../messages/en/auth.json";
import authEs from "../../../../../messages/es/auth.json";
import { Locale } from "../domain/Locale";

/** The key set every locale answers to. English is its source; the other locales mirror it exactly. */
export interface Messages {
  auth: typeof authEn;
}

/**
 * Every catalogue the application can render, by locale and namespace. Stated as static imports, so the
 * only thing that selects a catalogue is a {@link Locale} that already passed the allowlist: no request
 * value is ever turned into a path.
 */
export const CATALOGUES: Readonly<Record<Locale, Messages>> = {
  [Locale.EN]: { auth: authEn },
  [Locale.ES]: { auth: authEs },
};
