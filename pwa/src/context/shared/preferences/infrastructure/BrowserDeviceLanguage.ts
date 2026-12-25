import type { Locale } from "@/context/shared/i18n/domain/Locale";
import { readLocaleCookie } from "@/context/shared/i18n/infrastructure/localeCookie";
import type { DeviceLanguage } from "../domain/DeviceLanguage";

/** Holds a marker and never whose choice it was: nothing kept in the browser names a person. */
const UNCLAIMED_KEY = "erpify:language-unclaimed";

/**
 * The locale cookie, plus a marker in localStorage for a choice no account has taken. A browser that
 * refuses storage answers "claimed": a language is then not adopted by an account, rather than
 * adopted by the wrong one.
 */
export class BrowserDeviceLanguage implements DeviceLanguage {
  chosen(): Locale | null {
    return readLocaleCookie();
  }

  isUnclaimed(): boolean {
    try {
      return globalThis.localStorage.getItem(UNCLAIMED_KEY) !== null;
    } catch {
      return false;
    }
  }

  markUnclaimed(): void {
    try {
      globalThis.localStorage.setItem(UNCLAIMED_KEY, "1");
    } catch {
      // Storage refused: the choice still holds on this browser, and no account adopts it later.
    }
  }

  claim(): void {
    try {
      globalThis.localStorage.removeItem(UNCLAIMED_KEY);
    } catch {
      // Storage refused: there is no marker to remove.
    }
  }
}
