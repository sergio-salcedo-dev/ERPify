import { Locale } from "@/context/shared/i18n/domain/Locale";
import type { ProblemDetails, ProblemViolation } from "./ProblemDetails";

/**
 * The language each received problem says it is written in, and each of its violations with it, because an answer
 * has one. Kept beside them and not in them: it is no member of the wire body, so it is not copied with the payload.
 * A surface that copies a problem to write its own title does not carry over the language of the title it replaced,
 * while the violations it kept, and one handed on alone, stay in theirs.
 */
const STATED = new WeakMap<ProblemDetails | ProblemViolation, Locale>();

/** Notes the language an answer states for the problem it carries. */
export function receivedIn(problem: ProblemDetails, language: Locale): ProblemDetails {
  STATED.set(problem, language);
  // The guard at the wire does not look inside the violations, and only an object can be noted.
  if (Array.isArray(problem.violations)) {
    for (const violation of problem.violations) {
      if (typeof violation === "object" && violation !== null) STATED.set(violation, language);
    }
  }
  return problem;
}

/** The language of a problem's own sentences: the one its answer stated, else English, which this code is written in. */
export function problemLanguage(problem: ProblemDetails): Locale {
  return STATED.get(problem) ?? Locale.EN;
}

/** The language of one violation's message, by the same rule. */
export function violationLanguage(violation: ProblemViolation): Locale {
  return STATED.get(violation) ?? Locale.EN;
}
