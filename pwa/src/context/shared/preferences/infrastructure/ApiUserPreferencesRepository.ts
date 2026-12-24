import { inject, injectable } from "inversify";
import { API_ENDPOINTS } from "@/context/shared/http-client/infrastructure/ApiEndpoints";
import type { HttpClient, ResponseGuard } from "@/context/shared/http-client/domain/HttpClient";
import { isTheme, type Theme } from "@/context/shared/theme/domain/Theme";
import type { UserPreferences } from "../domain/UserPreferences";
import type { UserPreferencesRepository } from "../domain/UserPreferencesRepository";

/** The wire shape of `/me/preferences`, in both directions. */
interface PreferencesBody {
  theme: Theme;
}

interface PreferencesEnvelope {
  data: PreferencesBody;
}

/**
 * A theme this client does not know is a malformed answer rather than something to apply: the
 * value goes straight to the theming library, which would store whatever it is handed.
 */
const isPreferencesEnvelope: ResponseGuard<PreferencesEnvelope> = (
  body,
): body is PreferencesEnvelope => {
  if (typeof body !== "object" || body === null) return false;
  const data = (body as Partial<PreferencesEnvelope>).data;
  return typeof data === "object" && data !== null && isTheme(data.theme);
};

@injectable()
export class ApiUserPreferencesRepository implements UserPreferencesRepository {
  constructor(@inject("HttpClient") private readonly httpClient: HttpClient) {}

  async read(): Promise<UserPreferences> {
    const { data } = await this.httpClient.get(
      API_ENDPOINTS.IDENTITY.PREFERENCES,
      isPreferencesEnvelope,
    );
    return { theme: data.theme };
  }

  async replace(preferences: UserPreferences): Promise<UserPreferences> {
    const { data } = await this.httpClient.put<PreferencesBody, PreferencesEnvelope>(
      API_ENDPOINTS.IDENTITY.PREFERENCES_REPLACE,
      { theme: preferences.theme },
      isPreferencesEnvelope,
    );
    return { theme: data.theme };
  }
}
