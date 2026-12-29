import type { ProblemDetails } from "@/context/shared/error/domain/ProblemDetails";
import { SESSION_CHANGE_BUSY } from "@/context/shared/http-client/domain/HttpClient";

/**
 * Whether a switch that failed may have happened all the same, its answer lost on the way or on the server. One that
 * never got its turn was not sent.
 */
export function mayHaveSwitched({ status, type }: ProblemDetails): boolean {
  if (type === SESSION_CHANGE_BUSY) return false;
  return status === 0 || status >= 500;
}
