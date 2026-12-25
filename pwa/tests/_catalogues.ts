import { readdirSync, readFileSync, statSync } from "node:fs";
import path from "node:path";

/**
 * The message catalogues as they sit on disk: `messages/<locale>/<namespace>.json`. The gates that read
 * catalogues take their universe from here rather than from the registry the application imports, so a
 * file the registry forgot is still a file they see.
 */
const PWA_ROOT = path.resolve(__dirname, "..");
export const MESSAGES_ROOT = path.join(PWA_ROOT, "messages");
export const SRC_ROOT = path.join(PWA_ROOT, "src");

const CATALOGUE_EXTENSION = ".json";

export function relativeToPwa(file: string): string {
  return path.relative(PWA_ROOT, file);
}

export function localesOnDisk(): string[] {
  return readdirSync(MESSAGES_ROOT)
    .filter((entry) => statSync(path.join(MESSAGES_ROOT, entry)).isDirectory())
    .sort();
}

/** Every entry of a locale's directory, so a stray file or a nested folder is seen rather than skipped. */
export function entriesOf(locale: string): string[] {
  return readdirSync(path.join(MESSAGES_ROOT, locale)).sort();
}

export function namespacesOf(locale: string): string[] {
  return entriesOf(locale)
    .filter((entry) => entry.endsWith(CATALOGUE_EXTENSION))
    .map((entry) => entry.slice(0, -CATALOGUE_EXTENSION.length));
}

export function readCatalogue(locale: string, namespace: string): unknown {
  const file = path.join(MESSAGES_ROOT, locale, `${namespace}${CATALOGUE_EXTENSION}`);
  return JSON.parse(readFileSync(file, "utf8"));
}

export interface FlatCatalogue {
  /** Dotted key, namespace first, to the message it holds. */
  messages: Map<string, string>;
  /** Keys whose value is neither a message nor a group of messages. */
  malformed: string[];
}

/**
 * Flattens a catalogue to `namespace.group.key` → message. A leaf that is not a string is reported, never coerced,
 * and so is a key spelled with a dot: the library reads a dot as nesting, so `{ "a.b": … }` flattens to a key that
 * looks held and is never found.
 */
export function flatten(namespace: string, catalogue: unknown): FlatCatalogue {
  const flat: FlatCatalogue = { messages: new Map(), malformed: [] };
  const walk = (key: string, value: unknown): void => {
    if (typeof value === "string") {
      flat.messages.set(key, value);
    } else if (value !== null && typeof value === "object" && !Array.isArray(value)) {
      const entries = Object.entries(value);
      if (entries.length === 0) flat.malformed.push(key);
      for (const [child, nested] of entries) {
        if (child.includes(".")) flat.malformed.push(`${key}.${child}`);
        else walk(`${key}.${child}`, nested);
      }
    } else {
      flat.malformed.push(key);
    }
  };
  walk(namespace, catalogue);
  return flat;
}

export function flatCatalogueOf(locale: string): FlatCatalogue {
  const whole: FlatCatalogue = { messages: new Map(), malformed: [] };
  for (const namespace of namespacesOf(locale)) {
    const flat = flatten(namespace, readCatalogue(locale, namespace));
    for (const [key, message] of flat.messages) whole.messages.set(key, message);
    whole.malformed.push(...flat.malformed);
  }
  return whole;
}

export function sourceFiles(directory: string, extensions: ReadonlySet<string>): string[] {
  return readdirSync(directory).flatMap((entry) => {
    const full = path.join(directory, entry);
    if (statSync(full).isDirectory()) return sourceFiles(full, extensions);
    return extensions.has(path.extname(full)) ? [full] : [];
  });
}
