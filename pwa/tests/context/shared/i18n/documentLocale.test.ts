import { afterEach, describe, expect, it, vi } from "vitest";
import { documentLocale } from "@/context/shared/i18n/infrastructure/documentLocale";

describe("documentLocale", () => {
  afterEach(() => {
    vi.unstubAllGlobals();
    document.documentElement.removeAttribute("lang");
  });

  it("reads the language the document declares", () => {
    document.documentElement.lang = "es";
    expect(documentLocale()).toBe("es");
  });

  it("answers nothing for a language the application does not speak, or none", () => {
    expect(documentLocale()).toBeNull();
    document.documentElement.lang = "de";
    expect(documentLocale()).toBeNull();
  });

  it("answers nothing where there is no document", () => {
    vi.stubGlobal("document", undefined);
    expect(documentLocale()).toBeNull();
  });
});
