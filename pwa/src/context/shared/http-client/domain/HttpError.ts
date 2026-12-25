import type { ProblemDetails } from "@/context/shared/error/domain/ProblemDetails";

export class HttpError extends Error {
  readonly problem: ProblemDetails;

  constructor(problem: ProblemDetails) {
    // The title follows the reader's language and may name the record; a report has to read alike for everyone.
    super(`${problem.type} (${problem.status})`);
    this.name = "HttpError";
    this.problem = problem;
  }
}
