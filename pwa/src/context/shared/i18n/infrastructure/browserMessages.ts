import type { Locale } from "../domain/Locale";
import { CATALOGUES, type Messages } from "./catalogues";

type ServerOnlyNamespace = "about" | "flow" | "roadmap";

/**
 * What the root layout hands to the browser: every namespace but the long texts only Server Components read.
 * The provider's messages travel in the document of every page, so a namespace left out of them costs a reader
 * nothing until the page that shows it is rendered. A component that runs in the browser and asks for one of
 * those would find no words; `tests/server-only-namespaces.test.ts` refuses it.
 */
export function browserMessages(locale: Locale): Omit<Messages, ServerOnlyNamespace> {
  // eslint-disable-next-line @typescript-eslint/no-unused-vars -- named to be left out
  const { about, flow, roadmap, ...messages } = CATALOGUES[locale];
  return messages;
}
