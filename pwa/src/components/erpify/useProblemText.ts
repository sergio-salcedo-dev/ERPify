import { useLocale, useTranslations } from "next-intl";
import { problemLanguage } from "@/context/shared/error/domain/problemLanguage";
import type { ProblemDetails } from "@/context/shared/error/domain/ProblemDetails";
import { isUnexpectedProblem } from "@/context/shared/error/domain/unexpectedProblem";
import {
  MALFORMED_RESPONSE_ENVELOPE,
  NETWORK_ERROR,
  REQUEST_TIMEOUT,
  SESSION_CHANGE_BUSY,
} from "@/context/shared/http-client/domain/HttpClient";
import { Locale } from "@/context/shared/i18n/domain/Locale";
import { useSurfaceLocale } from "@/context/shared/i18n/infrastructure/ui/surfaceLocale";

interface ProblemText {
  title: string;
  titleLang: Locale;
  detail: string | undefined;
  detailLang: Locale;
}

/** What a surface says of a problem in place of the problem's own words, in the language of the surface. */
export interface SurfaceWords {
  title: string;
  /** Absent, the problem keeps its own detail; `null` shows none, where that detail would contradict the title. */
  detail?: string | null;
}

/**
 * What a problem says to the reader, and the language each part is in, which a surface has to declare because it
 * may sit on a page written in another one.
 *
 * A problem the API worded is shown as received, in the language its answer stated. The ones this application mints
 * never reached the API: their words are the catalogue's, except the detail of an unexpected envelope, which names
 * the endpoint for whoever investigates it, in English like every diagnostic. A failure of the page itself is one of
 * them, whatever detail it carries.
 *
 * `words` replaces the title, and the detail only where the surface says so: a surface with a headline of its own
 * hands over the problem untouched, and the detail under it is worded as anywhere else.
 */
export function useProblemText(problem: ProblemDetails, words?: SurfaceWords): ProblemText {
  const own = useOwnText(problem);
  const lang = useSurfaceLocale();
  if (words === undefined) return own;
  const titled = { ...own, title: words.title, titleLang: lang };
  return words.detail === undefined
    ? titled
    : { ...titled, detail: words.detail ?? undefined, detailLang: lang };
}

function useOwnText(problem: ProblemDetails): ProblemText {
  const t = useTranslations("errors");
  const locale = useLocale();

  if (isUnexpectedProblem(problem)) {
    return {
      title: t("pageFailure.title"),
      titleLang: locale,
      detail: t("pageFailure.detail"),
      detailLang: locale,
    };
  }

  switch (problem.type) {
    case NETWORK_ERROR:
      return {
        title: t("noAnswer.networkTitle"),
        titleLang: locale,
        detail: t("noAnswer.networkDetail"),
        detailLang: locale,
      };
    case REQUEST_TIMEOUT:
      return {
        title: t("noAnswer.timeoutTitle"),
        titleLang: locale,
        detail: t("noAnswer.timeoutDetail"),
        detailLang: locale,
      };
    case SESSION_CHANGE_BUSY:
      return {
        title: t("noAnswer.busyTitle"),
        titleLang: locale,
        detail: t("noAnswer.busyDetail"),
        detailLang: locale,
      };
    case MALFORMED_RESPONSE_ENVELOPE:
      return {
        title: t("unexpectedAnswer"),
        titleLang: locale,
        detail: problem.detail,
        detailLang: Locale.EN,
      };
    default: {
      const received = problemLanguage(problem);
      return {
        title: problem.title,
        titleLang: received,
        detail: problem.detail,
        detailLang: received,
      };
    }
  }
}
