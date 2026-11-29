import type { ProblemDetails } from "@/context/shared/error/domain/ProblemDetails";
import { NETWORK_ERROR, REQUEST_TIMEOUT } from "@/context/shared/http-client/domain/HttpClient";
import { HttpStatus } from "@/context/shared/http-client/domain/HttpStatus";
import { DocumentErasureProblemType } from "./DocumentEraser";

const UNKNOWN_SUFFIX = "The list has been reloaded; check the document before trying again.";

const TYPE_MESSAGE: ReadonlyMap<string, string> = new Map([
  [
    DocumentErasureProblemType.NOT_FOUND,
    "This document no longer exists. The list has been reloaded.",
  ],
  [
    DocumentErasureProblemType.LEDGER_UNAVAILABLE,
    "The erasure could not be recorded, so nothing was erased. Try again.",
  ],
  [
    DocumentErasureProblemType.OUTCOME_UNKNOWN,
    `It is not known whether the document was erased: the erasure may still complete. ${UNKNOWN_SUFFIX}`,
  ],
  [
    NETWORK_ERROR,
    `The connection to the server was lost, so it is not known whether the document was erased. ${UNKNOWN_SUFFIX}`,
  ],
  [
    REQUEST_TIMEOUT,
    `The server did not answer in time, so it is not known whether the document was erased. ${UNKNOWN_SUFFIX}`,
  ],
]);

const STATUS_MESSAGE: ReadonlyMap<number, string> = new Map([
  [HttpStatus.UNAUTHORIZED, "Your session has expired. Sign in again to continue."],
  [HttpStatus.FORBIDDEN, "You do not have permission to erase documents."],
  [
    HttpStatus.TOO_MANY_REQUESTS,
    "Too many password attempts. Wait a few minutes before trying again.",
  ],
]);

/** A proxy that answered for a server it lost: the erasure may have committed behind it. */
const GATEWAY_STATUSES: ReadonlySet<number> = new Set([
  HttpStatus.BAD_GATEWAY,
  HttpStatus.SERVICE_UNAVAILABLE,
  HttpStatus.GATEWAY_TIMEOUT,
]);

/**
 * The English headline for a failed document erasure, routed on the Problem Details `type`; status
 * only for the session, permission and proof-budget refusals whose `type` is not this route's, and
 * for a gateway answer. A wrong current password is not mapped: it belongs on the password field.
 */
export function documentEraseProblemMessage(problem: ProblemDetails): string {
  const byType = TYPE_MESSAGE.get(problem.type);
  if (byType !== undefined) return byType;
  if (GATEWAY_STATUSES.has(problem.status)) {
    return `The server could not be reached, so it is not known whether the document was erased. ${UNKNOWN_SUFFIX}`;
  }
  return STATUS_MESSAGE.get(problem.status) ?? "The document could not be erased.";
}
