import { readdirSync } from "node:fs";
import path from "node:path";

const NAMESPACES = readdirSync(path.resolve(__dirname, "../../../messages/en"))
  .filter((file) => file.endsWith(".json"))
  .map((file) => path.basename(file, ".json"));

/** What a message with no translation prints in its place: `namespace.key`, as deep as the key goes. */
const RAW_KEY = new RegExp(
  String.raw`(?<![\w./@-])(?:${NAMESPACES.join("|")})(?:\.[A-Za-z]\w*)+(?![\w/@-])`,
  "g",
);

/**
 * What a document shows and says, one text per line: its title, its visible text and the attributes that carry
 * copy. The text is the one the document holds, so a style that writes it in capitals does not disguise a key.
 * It runs inside the page, so it reaches nothing outside itself.
 */
export function shownText(): string {
  const spoken = ["aria-label", "aria-description", "title", "placeholder", "alt"];
  const said = spoken.flatMap((name) =>
    [...document.querySelectorAll(`[${name}]`)].map((element) => element.getAttribute(name) ?? ""),
  );

  const shown: string[] = [];
  const texts = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT);
  while (texts.nextNode()) {
    const holder = texts.currentNode.parentElement;
    if (holder === null || holder.closest("script, style, noscript, template") !== null) continue;
    // The options of a closed list have no box of their own.
    const box = holder.closest("select") ?? holder;
    if (box.checkVisibility({ visibilityProperty: true })) {
      shown.push(texts.currentNode.textContent ?? "");
    }
  }
  return [document.title, ...shown, ...said].join("\n");
}

/** The catalogue keys a text shows instead of their words. */
export function rawKeysIn(text: string): string[] {
  return text.match(RAW_KEY) ?? [];
}
