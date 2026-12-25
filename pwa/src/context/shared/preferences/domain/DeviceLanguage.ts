import type { Locale } from "@/context/shared/i18n/domain/Locale";
import type { UnclaimedChoice } from "./UnclaimedChoice";

/** The language this browser holds. */
export interface DeviceLanguage extends UnclaimedChoice {
  /** `null` when no language was ever chosen here, whatever the page is shown in. */
  chosen(): Locale | null;
}
