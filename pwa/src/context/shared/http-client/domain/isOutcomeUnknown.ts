import type { ProblemDetails } from "@/context/shared/error/domain/ProblemDetails";
import { UNEXPECTED_PROBLEM_TYPE } from "@/context/shared/error/domain/unexpectedProblem";
import { NETWORK_ERROR, REQUEST_TIMEOUT } from "./HttpClient";
import { HttpStatus } from "./HttpStatus";

/**
 * Whether nobody can say that a request that failed was not carried out: no answer arrived, or what answered was not
 * the application. A gateway that lost it, or a process that died, gives a server error with no problem document. One
 * that has it is the application's word that it failed.
 */
export function isOutcomeUnknown({ type, status }: ProblemDetails): boolean {
  if (type === NETWORK_ERROR || type === REQUEST_TIMEOUT) return true;
  return type === UNEXPECTED_PROBLEM_TYPE && status >= HttpStatus.INTERNAL_SERVER_ERROR;
}
