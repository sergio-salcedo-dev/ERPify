import type { ProblemDetails } from "@/context/shared/error/domain/ProblemDetails";
import { HttpStatus } from "@/context/shared/http-client/domain/HttpStatus";
import { DocumentErasureProblemType } from "./DocumentEraser";

/** Why a document erasure failed. The sentence is the surface's. */
export const DocumentEraseReason = {
  GONE: "gone",
  NOT_RECORDED: "not-recorded",
  MAY_COMPLETE: "may-complete",
  SIGNED_OUT: "signed-out",
  DENIED: "denied",
  THROTTLED: "throttled",
  REFUSED: "refused",
  UNKNOWN: "unknown",
} as const;

export type DocumentEraseReason = (typeof DocumentEraseReason)[keyof typeof DocumentEraseReason];

const TYPE_REASON: ReadonlyMap<string, DocumentEraseReason> = new Map([
  [DocumentErasureProblemType.NOT_FOUND, DocumentEraseReason.GONE],
  [DocumentErasureProblemType.LEDGER_UNAVAILABLE, DocumentEraseReason.NOT_RECORDED],
  [DocumentErasureProblemType.OUTCOME_UNKNOWN, DocumentEraseReason.MAY_COMPLETE],
]);

const STATUS_REASON: ReadonlyMap<number, DocumentEraseReason> = new Map([
  [HttpStatus.UNAUTHORIZED, DocumentEraseReason.SIGNED_OUT],
  [HttpStatus.FORBIDDEN, DocumentEraseReason.DENIED],
  [HttpStatus.TOO_MANY_REQUESTS, DocumentEraseReason.THROTTLED],
]);

function isClientRefusal(problem: ProblemDetails): boolean {
  return problem.status >= 400 && problem.status < HttpStatus.INTERNAL_SERVER_ERROR;
}

/**
 * Why a document erasure failed, routed on the Problem Details `type`; status only for the session,
 * permission and proof-budget refusals whose `type` is not this route's. Only a 4xx says the document
 * could not be erased: a 5xx, a lost connection, a timeout or a failure the client cannot place may
 * stand behind an erasure that committed — the route re-reads the document after its transaction — so
 * its outcome is not known. A wrong current password is not mapped: it belongs on the password field.
 */
export function documentEraseProblemReason(problem: ProblemDetails): DocumentEraseReason {
  const byType = TYPE_REASON.get(problem.type);
  if (byType !== undefined) return byType;
  if (!isClientRefusal(problem)) return DocumentEraseReason.UNKNOWN;
  return STATUS_REASON.get(problem.status) ?? DocumentEraseReason.REFUSED;
}
