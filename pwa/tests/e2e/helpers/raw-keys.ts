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

/** The catalogue keys a text shows instead of their words. */
export function rawKeysIn(text: string): string[] {
  return text.match(RAW_KEY) ?? [];
}
