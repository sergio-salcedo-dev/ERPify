import { ErrorTelemetryScope } from "@/context/shared/error/domain/ErrorTelemetryScope";
import type { ProblemDetails } from "@/context/shared/error/domain/ProblemDetails";
import { UNEXPECTED_PROBLEM_TYPE } from "@/context/shared/error/domain/unexpectedProblem";
import { HttpError } from "@/context/shared/http-client/domain/HttpError";
import { telemetry } from "@/context/shared/observability/infrastructure";
import { uuidV7 } from "@/context/shared/uuid/infrastructure/uuidV7";

/**
 * The problem to show for whatever a page caught: the server's own, or one minted here for a failure
 * that never became an HTTP answer. The cause of the second goes to telemetry and its message is not
 * put on the problem, because it is written for a developer. `useWordedProblem` gives it its words.
 */
export function problemOf(error: unknown): ProblemDetails {
  if (error instanceof HttpError) return error.problem;
  telemetry.error("A page failed on an error that is not an HTTP problem", {
    scope: ErrorTelemetryScope.PAGE,
    cause: error,
  });
  return {
    type: UNEXPECTED_PROBLEM_TYPE,
    title: "Unexpected error",
    status: 0,
    instance: uuidV7(),
    "correlation-id": uuidV7(),
  };
}
