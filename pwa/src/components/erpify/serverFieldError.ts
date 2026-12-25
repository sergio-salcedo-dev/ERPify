import { problemLanguage, violationLanguage } from "@/context/shared/error/domain/problemLanguage";
import type {
  ProblemDetails,
  ProblemViolation,
} from "@/context/shared/error/domain/ProblemDetails";
import type { Locale } from "@/context/shared/i18n/domain/Locale";

/** An error of a form's state. `types.lang` is present when the sentence is not the form's own. */
export interface FieldErrorText {
  message?: string;
  types?: Readonly<Record<string, unknown>>;
}

/** The `type` of a field error whose sentence the API wrote. */
export const SERVER_ISSUE = "server";

interface ServerFieldError {
  type: typeof SERVER_ISSUE;
  message: string;
  types: { lang: Locale };
}

/**
 * A refusal of the API as the error of the field it is about, for a form's `setError`. It keeps the language of the
 * answer, because the form around it may be written in another one; `<FormField error={errors.x}>` declares it.
 */
export function serverFieldError(problem: ProblemDetails): ServerFieldError {
  return {
    type: SERVER_ISSUE,
    message: problem.detail ?? problem.title,
    types: { lang: problemLanguage(problem) },
  };
}

/** One violation as the error of its field, in the language of the answer it came in. */
export function serverViolationError(violation: ProblemViolation): ServerFieldError {
  return {
    type: SERVER_ISSUE,
    message: violation.message,
    types: { lang: violationLanguage(violation) },
  };
}

/** The language a field error declares, or none when it is in the language of the form. */
export function languageOfFieldError(error: FieldErrorText): string | undefined {
  const lang = error.types?.lang;
  return typeof lang === "string" ? lang : undefined;
}
