import { describe, expect, it, vi } from "vitest";
import { ApiUserPreferencesRepository } from "@/context/shared/preferences/infrastructure/ApiUserPreferencesRepository";
import { API_ENDPOINTS } from "@/context/shared/http-client/infrastructure/ApiEndpoints";
import type { HttpClient, ResponseGuard } from "@/context/shared/http-client/domain/HttpClient";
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
    const get = vi.fn().mockResolvedValue({ data: { theme: "dark" } });

    const preferences = await new ApiUserPreferencesRepository(httpClient({ get })).read();

    expect(get).toHaveBeenCalledWith(API_ENDPOINTS.IDENTITY.PREFERENCES, expect.any(Function));
    expect(preferences).toEqual({ theme: Theme.DARK });
  });

  it("read() answers nothing for a person who never chose, rather than a default", async () => {
    const get = vi.fn().mockResolvedValue({ data: { theme: null } });

    expect(await new ApiUserPreferencesRepository(httpClient({ get })).read()).toBeNull();
  });

  it("refuses a null theme as the answer to a write", async () => {
    const put = vi.fn().mockResolvedValue({ data: { theme: "light" } });
    await new ApiUserPreferencesRepository(httpClient({ put })).replace({ theme: Theme.LIGHT });

    expect(guardHandedTo((put.mock.calls[0] ?? []).slice(0, 3))({ data: { theme: null } })).toBe(
      false,
    );
  });

  it("replace() PUTs the whole set and answers what the server now holds", async () => {
    const put = vi.fn().mockResolvedValue({ data: { theme: "light" } });

    const saved = await new ApiUserPreferencesRepository(httpClient({ put })).replace({
      theme: Theme.LIGHT,
    });

    // keepalive: a reload or a navigation right after the click must not abort the write.
    expect(put).toHaveBeenCalledWith(
      API_ENDPOINTS.IDENTITY.PREFERENCES_REPLACE,
      { theme: "light" },
      expect.any(Function),
      { keepalive: true },
    );
    expect(saved).toEqual({ theme: Theme.LIGHT });
  });

  it.each([
    ["a theme this client does not know", { data: { theme: "sepia" } }],
    ["a theme that is not a string", { data: { theme: 7 } }],
    ["no theme", { data: {} }],
    ["no envelope", { theme: "dark" }],
    ["a null body", null],
  ])("refuses %s as a malformed answer", async (_label, body) => {
    const get = vi.fn().mockResolvedValue({ data: { theme: "dark" } });
    await new ApiUserPreferencesRepository(httpClient({ get })).read();

    expect(guardHandedTo(get.mock.calls[0] ?? [])(body)).toBe(false);
  });

  it("accepts a null theme as nothing stored", async () => {
    const get = vi.fn().mockResolvedValue({ data: { theme: "dark" } });
    await new ApiUserPreferencesRepository(httpClient({ get })).read();

    expect(guardHandedTo(get.mock.calls[0] ?? [])({ data: { theme: null } })).toBe(true);
  });

  it("accepts every theme the domain knows", async () => {
    const get = vi.fn().mockResolvedValue({ data: { theme: "dark" } });
    await new ApiUserPreferencesRepository(httpClient({ get })).read();
    const guard = guardHandedTo(get.mock.calls[0] ?? []);

    for (const theme of Object.values(Theme)) expect(guard({ data: { theme } })).toBe(true);
  });
});
