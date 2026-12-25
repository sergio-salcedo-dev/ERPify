import { afterEach, describe, expect, it } from "vitest";
import { LOCALE_COOKIE, SUPPORTED_LOCALES } from "@/context/shared/i18n/domain/Locale";
import {
  readLocaleCookie,
  writeLocaleCookie,
} from "@/context/shared/i18n/infrastructure/localeCookie";
import { installCookieJar, removeCookieJar } from "../../../_cookieJar";

afterEach(removeCookieJar);

describe("the locale cookie", () => {
  it.each(SUPPORTED_LOCALES)(
    "holds %s, with the attributes the server's reader relies on",
    (locale) => {
      const { write } = installCookieJar();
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
    const { write } = installCookieJar();
    expect(writeLocaleCookie(candidate)).toBe(false);
    expect(write).not.toHaveBeenCalled();
  });

  it("answers false when the browser keeps no cookie, so the caller can say so", () => {
    const { write } = installCookieJar({ blocked: true });
    expect(writeLocaleCookie("es")).toBe(false);
    expect(write).toHaveBeenCalledOnce();
  });

  it("answers false when an older choice survives a refused write", () => {
    installCookieJar({ blocked: true, held: `${LOCALE_COOKIE}=en` });
    expect(writeLocaleCookie("es")).toBe(false);
  });

  it.each([
    ["the choice among other cookies", `theme=dark; ${LOCALE_COOKIE}=es; other=en`, "es"],
    ["nothing when it is absent", "theme=dark", null],
    ["nothing when it holds no supported language", `${LOCALE_COOKIE}=fr`, null],
    ["nothing from a cookie whose name only ends alike", `x-${LOCALE_COOKIE}=es`, null],
  ])("reads %s", (_case, held, expected) => {
    installCookieJar({ held });
    expect(readLocaleCookie()).toBe(expected);
  });
});
