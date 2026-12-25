import type { Locale } from "@/context/shared/i18n/domain/Locale";
import type { Theme } from "@/context/shared/theme/domain/Theme";

/**
 * What the signed-in person chose about how the application presents itself to them. The server
 * holds it, so it follows them across devices and sessions.
 *
 * `null` means they never chose. It is not a default: a caller that applied one would overwrite
 * what the device already shows.
 */
export interface UserPreferences {
  theme: Theme | null;
  language: Locale | null;
}

/** What a person has just chosen: only that, so storing it cannot undo another choice. */
export interface PreferenceChoice {
  theme?: Theme;
  language?: Locale;
}
