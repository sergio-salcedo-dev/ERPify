import type { ProblemDetails } from "@/context/shared/error/domain/ProblemDetails";

/** Whether a switch that failed may have happened all the same, its answer lost on the way or on the server. */
export function mayHaveSwitched({ status }: ProblemDetails): boolean {
  return status === 0 || status >= 500;
}
