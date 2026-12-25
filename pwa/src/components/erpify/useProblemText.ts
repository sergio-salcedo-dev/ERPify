import { useLocale, useTranslations } from "next-intl";
import type { ProblemDetails } from "@/context/shared/error/domain/ProblemDetails";
import {
  MALFORMED_RESPONSE_ENVELOPE,
  NETWORK_ERROR,
  REQUEST_TIMEOUT,
} from "@/context/shared/http-client/domain/HttpClient";
import { Locale } from "@/context/shared/i18n/domain/Locale";

/** RFC 9457's type for a problem that says no more than its status. */
const UNTYPED = "about:blank";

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
 * The API words its own problems in the language the request asked for, so they are shown as received. The three
 * this application mints never reached the API: their words are the catalogue's. The detail of an unexpected
 * envelope names the endpoint for whoever investigates it, in English like every diagnostic, and so is a problem
 * with no `type` of its own, which this application words around a failure it could not read.
 *
 * `writtenIn` is for a surface that replaced the title with its own sentence, which then stands whatever the type.
 */
export function useProblemText(problem: ProblemDetails, writtenIn?: Locale): ProblemText {
  const t = useTranslations("errors");
  const locale = useLocale();
  const asReceived = (lang: Locale): ProblemText => ({
    title: problem.title,
    titleLang: lang,
    detail: problem.detail,
    detailLang: lang,
  });

  if (writtenIn !== undefined) return asReceived(writtenIn);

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
    case UNTYPED:
      return asReceived(Locale.EN);
    default:
      return asReceived(locale);
  }
}
