import { createTranslator } from "next-intl";
import { Locale } from "@/context/shared/i18n/domain/Locale";
import { CATALOGUES, type Messages } from "@/context/shared/i18n/infrastructure/catalogues";

/**
 * `next-intl/server` for a test that calls a route's `generateMetadata`: the library's own refuses to run
 * outside a React Server Component. It answers from the REAL catalogue, in the locale the test asked for.
 * Mount it with `vi.mock("next-intl/server", () => import("<path>/_intlServer"))`.
 */
let locale: Locale = Locale.EN;

export function speak(next: Locale): void {
  locale = next;
}

export async function getTranslations<Namespace extends keyof Messages>(namespace: Namespace) {
  return createTranslator({ locale, messages: CATALOGUES[locale], namespace, timeZone: "UTC" });
}

export async function getLocale(): Promise<Locale> {
  return locale;
}
