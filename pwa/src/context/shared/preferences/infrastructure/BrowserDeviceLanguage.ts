import type { Locale } from "@/context/shared/i18n/domain/Locale";
import { readLocaleCookie } from "@/context/shared/i18n/infrastructure/localeCookie";
import type { DeviceLanguage } from "../domain/DeviceLanguage";
import { BrowserUnclaimedChoice } from "./BrowserUnclaimedChoice";

/** The locale cookie, and the marker that says no account has taken it. */
export class BrowserDeviceLanguage extends BrowserUnclaimedChoice implements DeviceLanguage {
  constructor() {
    super("language");
  }

  chosen(): Locale | null {
    return readLocaleCookie();
  }
}
