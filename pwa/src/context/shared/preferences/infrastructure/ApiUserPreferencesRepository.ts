import { inject, injectable } from "inversify";
import { API_ENDPOINTS } from "@/context/shared/http-client/infrastructure/ApiEndpoints";
import type { Narrowed } from "@/context/shared/http-client/infrastructure/Narrowed";
import type { HttpClient, ResponseGuard } from "@/context/shared/http-client/domain/HttpClient";
import type {
  ApiRequestBody,
  ApiResponseBody,
} from "@/context/shared/http-client/infrastructure/apiContract.generated";
import { parseLocale } from "@/context/shared/i18n/domain/Locale";
import { isTheme } from "@/context/shared/theme/domain/Theme";
import type { PreferenceChoice, UserPreferences } from "../domain/UserPreferences";
import type { UserPreferencesRepository } from "../domain/UserPreferencesRepository";

type WriteBody = ApiRequestBody<"iam_me_update_preferences">;

/**
 * The generated contract types each preference as a string, since the API validates the set rather
 * than declaring it. This narrows them to the values this client knows, which the guard enforces.
 */
interface Envelope {
  data: Narrowed<
    (
      ApiResponseBody<"iam_me_preferences", 200> | ApiResponseBody<"iam_me_update_preferences", 200>
    )["data"],
    { theme: string | null; language: string | null },
    UserPreferences
  >;
}

/**
 * A value this client does not know is a malformed answer rather than something to apply: a theme
 * goes straight to the theming library and a language to the cookie the next page is resolved from.
 */
const isEnvelope: ResponseGuard<Envelope> = (body): body is Envelope => {
  if (typeof body !== "object" || body === null) return false;
  const data = (body as { data?: unknown }).data;
  if (typeof data !== "object" || data === null) return false;
  const { theme, language } = data as { theme?: unknown; language?: unknown };
  return (
    (theme === null || isTheme(theme)) && (language === null || parseLocale(language) !== null)
  );
};

@injectable()
export class ApiUserPreferencesRepository implements UserPreferencesRepository {
  constructor(@inject("HttpClient") private readonly httpClient: HttpClient) {}

  async read(): Promise<UserPreferences> {
    const { data } = await this.httpClient.get(API_ENDPOINTS.IDENTITY.PREFERENCES, isEnvelope);
    return { theme: data.theme, language: data.language };
  }

  async save(choice: PreferenceChoice): Promise<void> {
    // Both members are optional, so they are written by name: a renamed one is an excess property here.
    const body: WriteBody = { theme: choice.theme, language: choice.language };
    await this.httpClient.put(
      API_ENDPOINTS.IDENTITY.PREFERENCES_SAVE,
      body,
      isEnvelope,
      // The choice is already on screen. Leaving the page right after must not take the write with it.
      { keepalive: true },
    );
  }
}
