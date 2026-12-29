import type { ProblemDetails } from "@/context/shared/error/domain/ProblemDetails";
import { NETWORK_ERROR, REQUEST_TIMEOUT } from "./HttpClient";

/** Whether no answer arrived, so nobody can say that the request was not carried out. */
export function isUnansweredProblem(problem: ProblemDetails): boolean {
  return problem.type === NETWORK_ERROR || problem.type === REQUEST_TIMEOUT;
}
