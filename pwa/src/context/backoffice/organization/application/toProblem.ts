import { HttpError } from "@/context/shared/http-client/domain/HttpError";
import { uuidV7 } from "@/context/shared/uuid/infrastructure/uuidV7";
import type { ProblemDetails } from "@/context/shared/error/domain/ProblemDetails";

/**
 * The problem a failed read is rendered from: the server's own when the failure is an HTTP one, and a
 * client-built stand-in otherwise (a refused pagination link, a programming error), so every failure reaches
 * the same error surface with a correlation id to quote.
 */
export function toProblem(error: unknown): ProblemDetails {
  if (error instanceof HttpError) return error.problem;
  return {
    type: "about:blank",
    title: "Unexpected error",
    status: 0,
    detail: error instanceof Error ? error.message : "Unknown error",
    instance: uuidV7(),
    "correlation-id": uuidV7(),
  };
}
