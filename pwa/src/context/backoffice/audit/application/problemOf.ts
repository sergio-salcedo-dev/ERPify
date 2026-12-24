import { HttpError } from "@/context/shared/http-client/domain/HttpError";
import { uuidV7 } from "@/context/shared/uuid/infrastructure/uuidV7";
import type { ProblemDetails } from "@/context/shared/error/domain/ProblemDetails";

/**
 * The problem a failed audit read is shown as: the API's own envelope when there is one, and
 * otherwise a client-side stand-in carrying the error's message, so a failure that never reached
 * the wire still renders through the same surface.
 */
export function problemOf(error: unknown): ProblemDetails {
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
