import { useLocale, useTranslations } from "next-intl";
import { problemLanguage } from "@/context/shared/error/domain/problemLanguage";
import type { ProblemDetails } from "@/context/shared/error/domain/ProblemDetails";
import { isUnexpectedProblem } from "@/context/shared/error/domain/unexpectedProblem";
import {
  MALFORMED_RESPONSE_ENVELOPE,
  NETWORK_ERROR,
  REQUEST_TIMEOUT,
} from "@/context/shared/http-client/domain/HttpClient";
import { Locale } from "@/context/shared/i18n/domain/Locale";

interface ProblemText {
  title: string;
  titleLang: Locale;
  detail: string | undefined;
  detailLang: Locale;
}

/**
 * What a problem says to the reader, and the language each part is in, which a surface has to declare because it
 * may sit on a page written in another one.
 *
 * A problem the API worded is shown as received, in the language its answer stated. The ones this application mints
 * never reached the API: their words are the catalogue's, except the detail of an unexpected envelope, which names
 * the endpoint for whoever investigates it, in English like every diagnostic. A failure of the page itself is one of
 * them, unless whoever minted it gave it a detail of its own.
 *
 * `writtenIn` is for a surface that replaced the words with its own, which then stand whatever the type; `detailLang`
 * goes with it when the surface kept the detail it was given.
 */
export function useProblemText(
  problem: ProblemDetails,
  writtenIn?: Locale,
  detailLang?: Locale,
): ProblemText {
  const t = useTranslations("errors");
  const locale = useLocale();
  const asReceived = (lang: Locale): ProblemText => ({
    title: problem.title,
    titleLang: lang,
    detail: problem.detail,
    detailLang: lang,
  });

  if (writtenIn !== undefined) {
    return { ...asReceived(writtenIn), detailLang: detailLang ?? writtenIn };
  }

  if (isUnexpectedProblem(problem) && problem.detail === undefined) {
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
    case MALFORMED_RESPONSE_ENVELOPE:
      return {
        title: t("unexpectedAnswer"),
        titleLang: locale,
        detail: problem.detail,
        detailLang: Locale.EN,
      };
    default:
      return asReceived(problemLanguage(problem));
  }
}
