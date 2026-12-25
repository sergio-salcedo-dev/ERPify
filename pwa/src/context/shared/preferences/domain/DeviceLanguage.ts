import type { Locale } from "@/context/shared/i18n/domain/Locale";

/**
 * The language this browser holds, which outlives a session and is shared by whoever uses the
 * browser. "Unclaimed" tells a language chosen here with nobody signed in, which the next person to
 * sign in may take over, from one an account already accounts for, which is not theirs to inherit.
 */
export interface DeviceLanguage {
  /** `null` when no language was ever chosen here, whatever the page is shown in. */
  chosen(): Locale | null;
  isUnclaimed(): boolean;
  markUnclaimed(): void;
  claim(): void;
}
