import { afterEach, describe, expect, it, vi } from "vitest";
import { generateMetadata } from "@/app/not-found";
import { Locale } from "@/context/shared/i18n/domain/Locale";
import { speak } from "../_intlServer";

vi.mock("next-intl/server", () => import("../_intlServer"));

describe("the page of an address that leads nowhere", () => {
  afterEach(() => speak(Locale.EN));

  it.each([
    [Locale.EN, "Page not found · Erpify"],
    [Locale.ES, "Página no encontrada · Erpify"],
  ])("is named as what it is in %s, not as the site", async (locale, title) => {
    speak(locale);
    expect((await generateMetadata()).title).toBe(title);
  });
});
