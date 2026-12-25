import { receivedIn } from "@/context/shared/error/domain/problemLanguage";
import type { HttpError } from "@/context/shared/http-client/domain/HttpError";
import { Locale } from "@/context/shared/i18n/domain/Locale";

/** The error as the HTTP adapter raises it when the API stated `Content-Language: es`. */
export function answeredInSpanish(error: HttpError): HttpError {
  receivedIn(error.problem, Locale.ES);
  return error;
}
