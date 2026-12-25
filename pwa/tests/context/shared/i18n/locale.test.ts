import { describe, expect, it } from "vitest";
import {
  Locale,
  LOCALE_COOKIE,
  parseLocale,
  SUPPORTED_LOCALES,
} from "@/context/shared/i18n/domain/Locale";
import { negotiateLocale } from "@/context/shared/i18n/domain/negotiateLocale";
import {
  installationDefaultLocale,
  resolveLocale,
} from "@/context/shared/i18n/domain/resolveLocale";

const FOUR_KIB = 4096;

describe("parseLocale", () => {
  it("admits exactly the supported tokens", () => {
    expect(SUPPORTED_LOCALES).toEqual(["en", "es"]);
    expect(parseLocale("en")).toBe(Locale.EN);
    expect(parseLocale("es")).toBe(Locale.ES);
  });

  it.each([
    ["an unknown language", "fr"],
    ["a region-qualified tag", "es-ES"],
    ["another letter case", "ES"],
    ["surrounding whitespace", " es"],
    ["a path traversal", "../../etc/passwd"],
    ["a traversal ending in a supported token", "../es"],
    ["markup", '"><script>alert(1)</script>'],
    ["a header injection", "es\r\nSet-Cookie: a=b"],
    ["4 KiB of a supported token", "es".repeat(FOUR_KIB / 2)],
    ["an empty string", ""],
    ["an object key every object answers to", "__proto__"],
    ["a non-string", 1],
    ["an array holding a supported token", ["es"]],
    ["nothing", undefined],
    ["null", null],
  ])("refuses %s", (_case, candidate) => {
    expect(parseLocale(candidate)).toBeNull();
  });
});

describe("negotiateLocale", () => {
  it.each([
    ["a bare supported tag", "es", Locale.ES],
    ["a region-qualified tag, by its primary subtag", "es-ES", Locale.ES],
    ["a tag in another letter case", "ES-es", Locale.ES],
    ["a browser's weighted list", "es-ES,es;q=0.9,en;q=0.8", Locale.ES],
    ["the heavier range over the earlier one", "en;q=0.3, es;q=0.9", Locale.ES],
    ["the earlier of two equally weighted ranges", "en, es", Locale.EN],
    ["a supported range behind unsupported ones", "fr-FR, de;q=0.9, es;q=0.1", Locale.ES],
    ["whitespace around the separators", " es ; q=0.5 , en ; q=0.4", Locale.ES],
    ["a refusal whose weight name is in upper case", "es;Q=0, en;q=0.5", Locale.EN],
    ["an earlier range weighed down in upper case", "en;Q=0.1, es;q=0.9", Locale.ES],
    ["a later range outweighing an upper-case weight", "es;Q=0.1,en;q=0.9", Locale.EN],
    ["whitespace around the weight's equals sign", "es; q = 0.1, en;q=0.5", Locale.EN],
    ["a parameter that is not a weight", "es;level=1, en;q=0.5", Locale.ES],
    ["a range whose second weight does not parse", "es;q=0.9;q=high, en;q=0.1", Locale.EN],
    ["a range whose weight has no value", "es;q, en;q=0.1", Locale.EN],
  ])("picks from %s", (_case, header, expected) => {
    expect(negotiateLocale(header)).toBe(expected);
  });

  it.each([
    ["no header", null],
    ["an undefined header", undefined],
    ["an empty header", ""],
    ["only unsupported languages", "fr-FR, de;q=0.9"],
    ["a wildcard, which names no language", "*"],
    ["a supported range the client refused with q=0", "es;q=0"],
    ["a weight that is not a number", "es;q=high"],
    ["a weight above one", "es;q=7"],
    ["a negative weight", "es;q=-1"],
    ["a tag that only starts with a supported token", "español"],
    ["a tag that only starts with a supported token and a digit", "es1"],
    ["markup", "<script>es</script>"],
    ["a path traversal", "../es"],
  ])("answers nothing for %s", (_case, header) => {
    expect(negotiateLocale(header)).toBeNull();
  });

  it("reads a bounded number of ranges, so a 4 KiB header cannot buy unbounded work", () => {
    const padding = "fr,".repeat(FOUR_KIB / 3);

    expect(negotiateLocale(`${padding}es`)).toBeNull();
    expect(negotiateLocale(`es,${padding}`)).toBe(Locale.ES);
  });
});

describe("resolveLocale", () => {
  const installationDefault = Locale.EN;

  it("prefers an allowlisted cookie over the header and the default", () => {
    expect(
      resolveLocale({ cookie: "es", acceptLanguage: "en", installationDefault: Locale.EN }),
    ).toBe(Locale.ES);
  });

  it("falls through an unrecognised cookie to the header", () => {
    expect(resolveLocale({ cookie: "fr", acceptLanguage: "es-ES", installationDefault })).toBe(
      Locale.ES,
    );
  });

  it.each([
    ["a path traversal", "../../messages/es"],
    ["markup", "<html lang=es>"],
    ["4 KiB", "e".repeat(FOUR_KIB)],
  ])("falls through a hostile cookie (%s) to the installation default", (_case, cookie) => {
    expect(resolveLocale({ cookie, acceptLanguage: null, installationDefault })).toBe(Locale.EN);
  });

  it("uses the installation default when neither cookie nor header names a supported language", () => {
    expect(
      resolveLocale({ cookie: undefined, acceptLanguage: "fr", installationDefault: Locale.ES }),
    ).toBe(Locale.ES);
  });

  it("only ever answers a supported locale", () => {
    const hostile = ["../es", "<es>", "ES", "", "x".repeat(FOUR_KIB)];

    for (const cookie of hostile) {
      for (const acceptLanguage of hostile) {
        expect(SUPPORTED_LOCALES).toContain(
          resolveLocale({ cookie, acceptLanguage, installationDefault }),
        );
      }
    }
  });
});

describe("installationDefaultLocale", () => {
  it("reads an allowlisted deploy-time value", () => {
    expect(installationDefaultLocale("es")).toBe(Locale.ES);
    expect(installationDefaultLocale("en")).toBe(Locale.EN);
  });

  it.each([
    ["unset", undefined],
    ["empty", ""],
    ["an unsupported language", "fr"],
    ["a region-qualified tag", "es-ES"],
    ["a path traversal", "../en"],
  ])("ships Spanish when the setting is %s", (_case, raw) => {
    expect(installationDefaultLocale(raw)).toBe(Locale.ES);
  });
});

describe("the locale cookie", () => {
  it("has the name the server reads and the switcher will write", () => {
    expect(LOCALE_COOKIE).toBe("erpify-locale");
  });
});
