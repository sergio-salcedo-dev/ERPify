import type { UserPreferences } from "./UserPreferences";

export const USER_PREFERENCES_REPOSITORY_KEY = "UserPreferencesRepository";

/** The signed-in person's own preferences. There is no way to name anybody else's. */
export interface UserPreferencesRepository {
  /**
   * Answers `null` for a person who never chose anything: "nothing stored" is not a default, and a
   * caller that applied one would overwrite what the device already shows.
   */
  read(): Promise<UserPreferences | null>;
  /** Replaces the whole set and answers what the server now holds. */
  replace(preferences: UserPreferences): Promise<UserPreferences>;
}
