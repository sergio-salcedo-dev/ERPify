import type { UserPreferences } from "./UserPreferences";

export const USER_PREFERENCES_REPOSITORY_KEY = "UserPreferencesRepository";

/** The signed-in person's own preferences. There is no way to name anybody else's. */
export interface UserPreferencesRepository {
  /** Answers the defaults for a person who never chose anything. */
  read(): Promise<UserPreferences>;
  /** Replaces the whole set and answers what the server now holds. */
  replace(preferences: UserPreferences): Promise<UserPreferences>;
}
