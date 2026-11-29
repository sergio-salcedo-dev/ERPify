import {
  retryAfterSecondsOf,
  type ProblemDetails,
} from "@/context/shared/error/domain/ProblemDetails";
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
]);

const STATUS_MESSAGE: ReadonlyMap<number, string> = new Map([
  [HttpStatus.UNAUTHORIZED, "Your session has expired. Sign in again to continue."],
  [HttpStatus.FORBIDDEN, "You do not have permission to erase documents."],
]);

function throttledMessage(problem: ProblemDetails): string {
  const seconds = retryAfterSecondsOf(problem);
  const unit = seconds === 1 ? "second" : "seconds";
  const wait = seconds === null ? "Wait a few minutes" : `Wait ${seconds} ${unit}`;
  return `Too many password attempts. The limit is shared with every other check of your password. ${wait} before trying again.`;
}

function isClientRefusal(problem: ProblemDetails): boolean {
  return problem.status >= 400 && problem.status < HttpStatus.INTERNAL_SERVER_ERROR;
}

/**
 * The English headline for a failed document erasure, routed on the Problem Details `type`; status
 * only for the session, permission and proof-budget refusals whose `type` is not this route's. Only
 * a 4xx says the document could not be erased: a 5xx, a lost connection, a timeout or a failure the
 * client cannot place may stand behind an erasure that committed — the route re-reads the document
 * after its transaction — so it says the outcome is not known. A wrong current password is not
 * mapped: it belongs on the password field.
 */
export function documentEraseProblemMessage(problem: ProblemDetails): string {
  const byType = TYPE_MESSAGE.get(problem.type);
  if (byType !== undefined) return byType;
  if (problem.status === HttpStatus.TOO_MANY_REQUESTS) return throttledMessage(problem);
  if (isClientRefusal(problem)) {
    return STATUS_MESSAGE.get(problem.status) ?? "The document could not be erased.";
  }
  return `It is not known whether the document was erased. ${UNKNOWN_SUFFIX}`;
}
