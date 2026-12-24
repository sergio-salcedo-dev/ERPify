import { inject, injectable } from "inversify";
import { API_ENDPOINTS } from "@/context/shared/http-client/infrastructure/ApiEndpoints";
import type { HttpClient, ResponseGuard } from "@/context/shared/http-client/domain/HttpClient";
import type {
  ApiRequestBody,
  ApiResponseBody,
} from "@/context/shared/http-client/infrastructure/apiContract.generated";
import { isTheme, type Theme } from "@/context/shared/theme/domain/Theme";
import type { UserPreferences } from "../domain/UserPreferences";
import type { UserPreferencesRepository } from "../domain/UserPreferencesRepository";

type WriteBody = ApiRequestBody<"iam_me_update_preferences">;

/**
 * The generated contract types a theme as a string, since the API validates the set rather than
 * declaring it. These narrow it to the themes this client knows, which the guards below enforce.
 */
type ReadEnvelope = ApiResponseBody<"iam_me_preferences", 200> & {
  /** A `null` theme is a preference the person never chose. */
  data: { theme: Theme | null };
};
type StoredEnvelope = ApiResponseBody<"iam_me_update_preferences", 200> & {
  data: { theme: Theme };
};

function dataOf(body: unknown): Record<string, unknown> | null {
  if (typeof body !== "object" || body === null) return null;
  const data = (body as { data?: unknown }).data;
  return typeof data === "object" && data !== null ? (data as Record<string, unknown>) : null;
}

/**
 * A theme this client does not know is a malformed answer rather than something to apply: the
 * value goes straight to the theming library, which would store whatever it is handed.
 */
const isStoredEnvelope: ResponseGuard<StoredEnvelope> = (body): body is StoredEnvelope =>
  isTheme(dataOf(body)?.theme);

const isReadEnvelope: ResponseGuard<ReadEnvelope> = (body): body is ReadEnvelope => {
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
    const { data } = await this.httpClient.put<WriteBody, StoredEnvelope>(
      API_ENDPOINTS.IDENTITY.PREFERENCES_REPLACE,
      { theme: preferences.theme },
      isStoredEnvelope,
      // The choice is already on screen. Leaving the page right after must not take the write with it.
      { keepalive: true },
    );
    return { theme: data.theme };
  }
}
