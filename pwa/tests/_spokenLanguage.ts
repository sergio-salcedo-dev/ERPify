import { parse, TYPE, type MessageFormatElement } from "@formatjs/icu-messageformat-parser";
import { Locale } from "@/context/shared/i18n/domain/Locale";
import { CATALOGUES } from "@/context/shared/i18n/infrastructure/catalogues";

/** The language a reader is told `element` is in: the nearest declaration above it. */
export function languageOf(element: Element): string | null {
  return element.closest("[lang]")?.getAttribute("lang") ?? null;
}

const NAMING_ATTRIBUTES = ["aria-label", "title", "placeholder", "alt"] as const;
const ANYTHING = String.raw`[\s\S]*`;

function escaped(text: string): string {
  return text.replaceAll(/[.*+?^${}()|[\]\\]/g, String.raw`\$&`);
}

/** What a message can say, its arguments left open. */
function patternOf(elements: readonly MessageFormatElement[]): string {
  return elements
    .map((element) => {
      if (element.type === TYPE.literal) return escaped(element.value);
      if (element.type !== TYPE.plural && element.type !== TYPE.select) return ANYTHING;
      return `(?:${Object.values(element.options)
        .map((option) => patternOf(option.value))
        .join("|")})`;
    })
    .join("");
}

type Messages = { readonly [key: string]: string | Messages };

function sentencesOf(messages: Messages): string[] {
  return Object.values(messages).flatMap((value) =>
    typeof value === "string" ? [value] : sentencesOf(value),
  );
}

/** Every sentence a catalogue can write, as one expression per message. */
function vocabularyOf(locale: Locale): RegExp[] {
  return sentencesOf(CATALOGUES[locale] as unknown as Messages).map(
    (message) => new RegExp(`^${patternOf(parse(message))}$`),
  );
}

const VOCABULARY = {
  [Locale.EN]: vocabularyOf(Locale.EN),
  [Locale.ES]: vocabularyOf(Locale.ES),
};

function says(locale: Locale, text: string): boolean {
  return VOCABULARY[locale].some((sentence) => sentence.test(text));
}

interface Spoken {
  readonly element: Element;
  /** The words as they stand, then the whole phrase they are part of. */
  readonly readings: readonly string[];
}

function spokenIn(root: Element): Spoken[] {
  const spoken: Spoken[] = [];
  for (const element of [root, ...root.querySelectorAll("*")]) {
    if (["SCRIPT", "STYLE"].includes(element.tagName)) continue;
    for (const node of element.childNodes) {
      if (node.nodeType !== Node.TEXT_NODE) continue;
      const readings = [node.textContent ?? "", element.textContent ?? ""];
      spoken.push({ element, readings: readings.map((reading) => reading.trim()) });
    }
    for (const attribute of NAMING_ATTRIBUTES) {
      const value = element.getAttribute(attribute)?.trim();
      if (value !== undefined) spoken.push({ element, readings: [value] });
    }
  }
  return spoken.filter(({ readings }) => /\p{L}/u.test(readings[0] ?? ""));
}

/**
 * The words on screen whose declared language is not the one they are written in, for a Spanish reader.
 * What is declared Spanish must be a sentence of the Spanish catalogue or one of `data` — a name, an id, a
 * date; what is declared English must not be a sentence only the Spanish catalogue writes.
 */
export function misdeclaredWords(data: readonly (string | RegExp)[] = []): string[] {
  const isData = (text: string): boolean =>
    data.some((known) => (typeof known === "string" ? known === text : known.test(text)));
  const wrong = spokenIn(document.body).filter(({ element, readings }) => {
    const language = languageOf(element);
    if (language === Locale.ES) {
      return !readings.some((reading) => says(Locale.ES, reading)) && !isData(readings[0] ?? "");
    }
    const text = readings[0] ?? "";
    return says(Locale.ES, text) && !says(Locale.EN, text) && !isData(text);
  });
  return [
    ...new Set(wrong.map(({ element, readings }) => `${languageOf(element)}: ${readings[0]}`)),
  ];
}
