import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { CATALOGUES } from "@/context/shared/i18n/infrastructure/catalogues";

let cookie: string | undefined;
let acceptLanguage: string | null;

vi.mock("next/headers", () => ({
  cookies: async () => ({
    get: (name: string) =>
      name === "erpify-locale" && cookie !== undefined ? { name, value: cookie } : undefined,
  }),
  headers: async () => ({
    get: (name: string) => (name === "accept-language" ? acceptLanguage : null),
  }),
}));

// The library's wrapper only registers the function; returning it lets the test call what a request runs.
vi.mock("next-intl/server", () => ({
  getRequestConfig: (resolve: unknown) => resolve,
}));

import requestConfig from "@/context/shared/i18n/infrastructure/request";

type Resolve = (params?: { locale?: string }) => Promise<{ locale: string; messages: unknown }>;
const configFor = requestConfig as unknown as (params: { locale?: string }) => ReturnType<Resolve>;
const resolve: Resolve = (params = {}) => configFor(params);

beforeEach(() => {
  cookie = undefined;
  acceptLanguage = null;
  vi.stubEnv("APP_DEFAULT_LOCALE", "");
});

afterEach(() => {
  vi.unstubAllEnvs();
});

describe("the request's language", () => {
  it("is the cookie's when it names a supported language, with that language's messages", async () => {
    cookie = "es";
    acceptLanguage = "en";

    expect(await resolve()).toEqual({ locale: "es", messages: CATALOGUES.es });
  });

  it("is the browser's when there is no cookie", async () => {
    acceptLanguage = "es-ES,es;q=0.9,en;q=0.8";

    expect(await resolve()).toEqual({ locale: "es", messages: CATALOGUES.es });
  });

  it.each([
    ["a path traversal", "../../messages/es"],
    ["markup", '"><script>alert(1)</script>'],
    ["an unsupported language", "fr"],
    ["4 KiB", "es".repeat(2048)],
  ])("passes over a cookie holding %s, to the browser's language", async (_case, value) => {
    cookie = value;
    acceptLanguage = "en-US,en;q=0.9";

    expect(await resolve()).toEqual({ locale: "en", messages: CATALOGUES.en });
  });

  it("is English for a browser asking for English, whatever the installation speaks", async () => {
    acceptLanguage = "en-US,en;q=0.9";

    expect(await resolve()).toEqual({ locale: "en", messages: CATALOGUES.en });
  });

  it("is Spanish when nothing asks for a language and the installation sets none", async () => {
    vi.stubEnv("APP_DEFAULT_LOCALE", "");

    expect(await resolve()).toEqual({ locale: "es", messages: CATALOGUES.es });
  });

  it("is the installation's when nothing else asks for a supported language", async () => {
    vi.stubEnv("APP_DEFAULT_LOCALE", "en");
    acceptLanguage = "fr";

    expect(await resolve()).toEqual({ locale: "en", messages: CATALOGUES.en });
  });

  it("is Spanish when the installation's setting is outside the allowlist", async () => {
    vi.stubEnv("APP_DEFAULT_LOCALE", "../en");
    cookie = "fr";
    acceptLanguage = "de";

    expect((await resolve()).locale).toBe("es");
  });

  it("is the one a caller names, over everything the request asks for", async () => {
    cookie = "en";
    acceptLanguage = "en";

    expect(await resolve({ locale: "es" })).toEqual({ locale: "es", messages: CATALOGUES.es });
  });

  it("passes over a named language outside the allowlist, to the request's", async () => {
    cookie = "es";
    vi.stubEnv("APP_DEFAULT_LOCALE", "en");

    expect(await resolve({ locale: "../en" })).toEqual({ locale: "es", messages: CATALOGUES.es });
  });

  it("puts the installation's setting behind the cookie and the browser", async () => {
    vi.stubEnv("APP_DEFAULT_LOCALE", "en");
    acceptLanguage = "es-ES";

    expect((await resolve()).locale).toBe("es");

    cookie = "en";
    vi.stubEnv("APP_DEFAULT_LOCALE", "es");

    expect((await resolve()).locale).toBe("en");
  });
});
