import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { LOCALE_COOKIE, SUPPORTED_LOCALES } from "@/context/shared/i18n/domain/Locale";
import { writeLocaleCookie } from "@/context/shared/i18n/infrastructure/writeLocaleCookie";

const write = vi.fn<(cookie: string) => void>();

beforeEach(() => {
  write.mockClear();
  Object.defineProperty(document, "cookie", { configurable: true, get: () => "", set: write });
});

afterEach(() => {
  Reflect.deleteProperty(document, "cookie");
});

describe("the locale cookie", () => {
  it.each(SUPPORTED_LOCALES)(
    "holds %s, with the attributes the server's reader relies on",
    (locale) => {
      expect(writeLocaleCookie(locale)).toBe(true);
      expect(write).toHaveBeenCalledExactlyOnceWith(
        `${LOCALE_COOKIE}=${locale}; Path=/; Max-Age=31536000; SameSite=Lax; Secure`,
      );
    },
  );

  it.each([
    ["another language", "fr"],
    ["a regional tag", "es-ES"],
    ["another case", "ES"],
    ["padding", " es"],
    ["an attribute smuggled behind a token", "es; Domain=evil.test"],
    ["a second cookie", "es\r\nSet-Cookie: session=1"],
    ["markup", '"><script>'],
    ["an object key every object has", "constructor"],
    ["nothing", null],
    ["a missing value", undefined],
    ["a list holding a token", ["es"]],
  ])("is never written with %s", (_case, candidate) => {
    expect(writeLocaleCookie(candidate)).toBe(false);
    expect(write).not.toHaveBeenCalled();
  });
});
