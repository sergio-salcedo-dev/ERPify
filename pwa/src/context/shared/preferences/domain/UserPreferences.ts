import type { Theme } from "@/context/shared/theme/domain/Theme";

/**
 * What the signed-in person chose about how the application presents itself to them. The server
 * holds it, so it follows them across devices and sessions.
 */
export interface UserPreferences {
  theme: Theme;
}
