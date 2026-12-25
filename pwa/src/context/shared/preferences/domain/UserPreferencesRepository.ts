import type { PreferenceChoice, UserPreferences } from "./UserPreferences";

export const USER_PREFERENCES_REPOSITORY_KEY = "UserPreferencesRepository";

/** The signed-in person's own preferences. There is no way to name anybody else's. */
export interface UserPreferencesRepository {
  read(): Promise<UserPreferences>;
  /** Stores what was chosen. A preference the choice does not name keeps its stored value. */
  save(choice: PreferenceChoice): Promise<void>;
}
