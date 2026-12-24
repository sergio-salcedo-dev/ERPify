import { inject, injectable } from "inversify";
import { API_ENDPOINTS } from "@/context/shared/http-client/infrastructure/ApiEndpoints";
import type { HttpClient, ResponseGuard } from "@/context/shared/http-client/domain/HttpClient";
import { isTheme, type Theme } from "@/context/shared/theme/domain/Theme";
import type { UserPreferences } from "../domain/UserPreferences";
import type { UserPreferencesRepository } from "../domain/UserPreferencesRepository";

/** What a write sends and answers: every preference has a value. */
interface StoredPreferencesBody {
  theme: Theme;
}

/** What a read answers: a `null` member is a preference the person never chose. */
interface ReadPreferencesBody {
  theme: Theme | null;
}

interface Envelope<T> {
  data: T;
}

function dataOf(body: unknown): Record<string, unknown> | null {
  if (typeof body !== "object" || body === null) return null;
  const data = (body as { data?: unknown }).data;
  return typeof data === "object" && data !== null ? (data as Record<string, unknown>) : null;
}

/**
 * A theme this client does not know is a malformed answer rather than something to apply: the
 * value goes straight to the theming library, which would store whatever it is handed.
 */
const isStoredEnvelope: ResponseGuard<Envelope<StoredPreferencesBody>> = (
  body,
): body is Envelope<StoredPreferencesBody> => isTheme(dataOf(body)?.theme);

const isReadEnvelope: ResponseGuard<Envelope<ReadPreferencesBody>> = (
  body,
): body is Envelope<ReadPreferencesBody> => {
  const data = dataOf(body);
  return data !== null && (data.theme === null || isTheme(data.theme));
};

@injectable()
export class ApiUserPreferencesRepository implements UserPreferencesRepository {
  constructor(@inject("HttpClient") private readonly httpClient: HttpClient) {}

  async read(): Promise<UserPreferences | null> {
    const { data } = await this.httpClient.get(API_ENDPOINTS.IDENTITY.PREFERENCES, isReadEnvelope);
    return data.theme === null ? null : { theme: data.theme };
  }

  async replace(preferences: UserPreferences): Promise<UserPreferences> {
    const { data } = await this.httpClient.put<
      StoredPreferencesBody,
      Envelope<StoredPreferencesBody>
    >(
      API_ENDPOINTS.IDENTITY.PREFERENCES_REPLACE,
      { theme: preferences.theme },
      isStoredEnvelope,
      // The choice is already on screen. Leaving the page right after must not take the write with it.
      { keepalive: true },
    );
    return { theme: data.theme };
  }
}
