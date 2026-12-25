import { Locale } from "@/context/shared/i18n/domain/Locale";
import type { ProblemDetails } from "./ProblemDetails";

/**
 * The language each received problem says it is written in. Kept beside the problem and not in it: it is no member of
 * the wire body, so it is not copied with the payload, and a surface that copies a problem to write its own title
 * does not carry over the language of the title it replaced.
 */
const STATED = new WeakMap<ProblemDetails, Locale>();

/** Notes the language an answer states for the problem it carries. */
export function receivedIn(problem: ProblemDetails, language: Locale): ProblemDetails {
  STATED.set(problem, language);
  return problem;
}

/** The language of a problem's own sentences: the one its answer stated, else English, which this code is written in. */
export function problemLanguage(problem: ProblemDetails): Locale {
  return STATED.get(problem) ?? Locale.EN;
}
