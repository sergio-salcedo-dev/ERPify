import type { ProblemDetails } from "./ProblemDetails";

/** RFC 9457's own "no specific type"; with status 0, a failure of the page and not an answer. */
export const UNEXPECTED_PROBLEM_TYPE = "about:blank";

export function isUnexpectedProblem(problem: ProblemDetails): boolean {
  return problem.type === UNEXPECTED_PROBLEM_TYPE && problem.status === 0;
}
