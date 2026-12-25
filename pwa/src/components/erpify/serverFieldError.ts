import { problemLanguage } from "@/context/shared/error/domain/problemLanguage";
import type { ProblemDetails } from "@/context/shared/error/domain/ProblemDetails";
import type { Locale } from "@/context/shared/i18n/domain/Locale";

/** An error of a form's state. `types.lang` is present when the sentence is not the form's own. */
export interface FieldErrorText {
  message?: string;
  types?: Readonly<Record<string, unknown>>;
}

interface ServerFieldError {
  type: "server";
  message: string;
  types: { lang: Locale };
}

/**
 * A refusal of the API as the error of the field it is about, for a form's `setError`. It keeps the language of the
 * answer, because the form around it may be written in another one; `<FormField error={errors.x}>` declares it.
 */
export function serverFieldError(problem: ProblemDetails): ServerFieldError {
  return {
    type: "server",
    message: problem.detail ?? problem.title,
    types: { lang: problemLanguage(problem) },
  };
}

/** The language a field error declares, or none when it is in the language of the form. */
export function languageOfFieldError(error: FieldErrorText): string | undefined {
  const lang = error.types?.lang;
  return typeof lang === "string" ? lang : undefined;
}
