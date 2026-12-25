import { describe, expect, it, vi } from "vitest";
import { ApiUserPreferencesRepository } from "@/context/shared/preferences/infrastructure/ApiUserPreferencesRepository";
import { API_ENDPOINTS } from "@/context/shared/http-client/infrastructure/ApiEndpoints";
import type { HttpClient, ResponseGuard } from "@/context/shared/http-client/domain/HttpClient";
import { Locale } from "@/context/shared/i18n/domain/Locale";
import { Theme } from "@/context/shared/theme/domain/Theme";

function httpClient(overrides: Partial<HttpClient>): HttpClient {
  return {
    get: vi.fn(),
    post: vi.fn(),
    put: vi.fn(),
    patch: vi.fn(),
    putRaw: vi.fn(),
    delete: vi.fn(),
    ...overrides,
  };
}

function guardHandedTo(call: unknown[]): ResponseGuard<unknown> {
  const guard = call.at(-1);
  if (typeof guard !== "function") throw new Error("no response guard was handed to the client");
  return guard as ResponseGuard<unknown>;
}

describe("ApiUserPreferencesRepository", () => {
  it("read() unwraps the {data} envelope from GET /me/preferences", async () => {
    const get = vi.fn().mockResolvedValue({ data: { theme: "dark", language: "es" } });

    const preferences = await new ApiUserPreferencesRepository(httpClient({ get })).read();

    expect(get).toHaveBeenCalledWith(API_ENDPOINTS.IDENTITY.PREFERENCES, expect.any(Function));
    expect(preferences).toEqual({ theme: Theme.DARK, language: Locale.ES });
  });

  it("read() says which preferences the person never chose, rather than a default", async () => {
    const get = vi.fn().mockResolvedValue({ data: { theme: null, language: null } });

    expect(await new ApiUserPreferencesRepository(httpClient({ get })).read()).toEqual({
      theme: null,
      language: null,
    });
  });

  it.each([
    ["a theme", { theme: Theme.LIGHT }, { theme: "light" }],
    ["a language", { language: Locale.ES }, { language: "es" }],
  ])("save() sends %s and nothing about the other preference", async (_label, choice, body) => {
    const put = vi.fn().mockResolvedValue({ data: { theme: "light", language: "es" } });

    await new ApiUserPreferencesRepository(httpClient({ put })).save(choice);

    // keepalive: a reload or a navigation right after the click must not abort the write.
    expect(put).toHaveBeenCalledWith(
      API_ENDPOINTS.IDENTITY.PREFERENCES_SAVE,
      body,
      expect.any(Function),
      { keepalive: true },
    );
  });

  async function readGuard(): Promise<ResponseGuard<unknown>> {
    const get = vi.fn().mockResolvedValue({ data: { theme: null, language: null } });
    await new ApiUserPreferencesRepository(httpClient({ get })).read();
    return guardHandedTo(get.mock.calls[0] ?? []);
  }

  it.each([
    ["a theme this client does not know", { data: { theme: "sepia", language: null } }],
    ["a theme that is not a string", { data: { theme: 7, language: null } }],
    ["no theme", { data: { language: "es" } }],
    ["a language this client does not speak", { data: { theme: null, language: "fr" } }],
    ["a language in another spelling", { data: { theme: null, language: "ES" } }],
    ["a language carrying cookie attributes", { data: { theme: null, language: "es; Path=/x" } }],
    ["no language", { data: { theme: "dark" } }],
    ["no envelope", { theme: "dark", language: "es" }],
    ["a null body", null],
  ])("refuses %s as a malformed answer", async (_label, body) => {
    expect((await readGuard())(body)).toBe(false);
  });

  it("accepts every value the domain knows, and none chosen", async () => {
    const guard = await readGuard();

    for (const theme of [...Object.values(Theme), null])
      for (const language of [...Object.values(Locale), null])
        expect(guard({ data: { theme, language } })).toBe(true);
  });
});
