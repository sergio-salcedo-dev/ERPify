import { useLocale, useTranslations } from "next-intl";
import type { ProblemDetails } from "@/context/shared/error/domain/ProblemDetails";
import { isUnexpectedProblem } from "@/context/shared/error/domain/unexpectedProblem";
import type { Locale } from "@/context/shared/i18n/domain/Locale";

export interface WordedProblem {
  readonly problem: ProblemDetails | null;
  /** The language of the words given here; absent when the words are the server's. */
  readonly lang: Locale | undefined;
}

/** A failure of the page itself in the reader's language; any other problem as it was sent. */
export function useWordedProblem(problem: ProblemDetails | null): WordedProblem {
  const t = useTranslations("errors");
  const lang = useLocale();
  if (problem === null || !isUnexpectedProblem(problem)) return { problem, lang: undefined };
  return {
    problem: { ...problem, title: t("pageFailure.title"), detail: t("pageFailure.detail") },
    lang,
  };
}
