import { HttpError } from "@/context/shared/http-client/domain/HttpError";
import { HttpStatus } from "@/context/shared/http-client/domain/HttpStatus";
import { SharedProblemType } from "@/context/shared/error/domain/SharedProblemType";

/**
 * True when the API refused a pagination link because its cursor no longer opens: the deployment's secret
 * rotated, a release changed the cursor format, or the link was minted for another query. The link is dead
 * for good, and the list it belongs to is still there, so the remedy is the list's first page rather than
 * an error screen. A caller restarts ONCE, from a request that carries no cursor; the same answer to that
 * request is a fault and is shown as one.
 */
export function isDeadCursor(reason: unknown): boolean {
  return (
    reason instanceof HttpError &&
    reason.problem.status === HttpStatus.UNPROCESSABLE_ENTITY &&
    reason.problem.type === SharedProblemType.INVALID_CURSOR
  );
}
