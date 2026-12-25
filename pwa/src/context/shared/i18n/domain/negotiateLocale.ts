import { parseLocale, type Locale } from "./Locale";

/**
 * How many ranges of an `Accept-Language` header are read. A browser sends a handful; the bound is what
 * keeps a header of arbitrary length from costing more than a fixed amount of work.
 */
const MAX_RANGES = 16;

/** An RFC 9110 weight: `0` to `1` with at most three decimals. */
const QUALITY = /^(?:0(?:\.\d{0,3})?|1(?:\.0{0,3})?)$/;

interface WeightedLocale {
  locale: Locale;
  quality: number;
}

/**
 * The weight a range carries: `1` when it names none, `null` when anything it names `q` is not a weight. The
 * name is case-insensitive and may be spaced from its value, so a refusal spelled `Q=0` is still a refusal.
 */
function qualityOf(parameters: readonly string[]): number | null {
  let quality: number | null = null;
  for (const parameter of parameters) {
    const [name = "", ...value] = parameter.split("=");
    if (name.trim().toLowerCase() !== "q") continue;
    const weight = value.join("=").trim();
    if (!QUALITY.test(weight)) return null;
    quality ??= Number(weight);
  }
  return quality ?? 1;
}

function weigh(range: string): WeightedLocale | null {
  const [tag = "", ...parameters] = range.split(";");
  // A language tag is case-insensitive and its primary subtag is the language: `es-ES` and `ES` both ask
  // for Spanish. The subtag is matched whole, so a tag merely starting with a supported token asks for nothing.
  const [primary = ""] = tag.trim().toLowerCase().split("-");
  const locale = parseLocale(primary);
  const quality = qualityOf(parameters);
  return locale === null || quality === null || quality === 0 ? null : { locale, quality };
}

/**
 * The supported language an `Accept-Language` header asks for most, or `null` when it asks for none.
 * Among equal weights the earlier range wins. A wildcard names no language, so it never answers.
 */
export function negotiateLocale(acceptLanguage: string | null | undefined): Locale | null {
  if (!acceptLanguage) return null;
  let best: WeightedLocale | null = null;
  for (const range of acceptLanguage.split(",", MAX_RANGES)) {
    const candidate = weigh(range);
    if (candidate !== null && (best === null || candidate.quality > best.quality)) {
      best = candidate;
    }
  }
  return best?.locale ?? null;
}
