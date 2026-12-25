import type { ProblemDetails } from "@/context/shared/error/domain/ProblemDetails";
import {
  MALFORMED_RESPONSE_ENVELOPE,
  NETWORK_ERROR,
  REQUEST_TIMEOUT,
} from "@/context/shared/http-client/domain/HttpClient";
import { HttpStatus } from "@/context/shared/http-client/domain/HttpStatus";
import { DocumentProblemType } from "@/context/shared/documents/domain/DocumentProblemType";
import {
  DocumentUploadReason,
  documentUploadProblemReason,
} from "@/context/shared/documents/domain/documentUploadProblemReason";
import { BankAccountProblemType } from "./BankAccountProblemType";

/** Which of the two steps of filing evidence failed: the original may already be filed after `attach`. */
export const EvidenceAttachStage = {
  UPLOAD: "upload",
  ATTACH: "attach",
} as const;

export type EvidenceAttachStage = (typeof EvidenceAttachStage)[keyof typeof EvidenceAttachStage];

/** Where a failed attempt stands, as far as the client can know. */
export interface EvidenceFailureContext {
  readonly stage: EvidenceAttachStage;
  /** Upload stage only: the body had started, so the server may have filed the document. */
  readonly contentSent: boolean;
}

/** Why a step of filing evidence failed: what the upload can answer, plus what only this surface knows. */
export const EvidenceAttachReason = {
  ...DocumentUploadReason,
  ACCOUNT_GONE: "account-gone",
  UNAVAILABLE: "unavailable",
  RETENTION_MISMATCH: "retention-mismatch",
  ALREADY_ATTACHED: "already-attached",
  ATTACHED_ELSEWHERE: "attached-elsewhere",
  READ_ONLY: "read-only",
  SIGNED_OUT: "signed-out",
  DENIED: "denied",
  NOT_UPLOADED: "not-uploaded",
  NOT_ATTACHED: "not-attached",
} as const;

export type EvidenceAttachReason = (typeof EvidenceAttachReason)[keyof typeof EvidenceAttachReason];

const EVIDENCE_TYPE_REASON: ReadonlyMap<string, EvidenceAttachReason> = new Map([
  [BankAccountProblemType.NOT_FOUND, EvidenceAttachReason.ACCOUNT_GONE],
  [BankAccountProblemType.EVIDENCE_UNAVAILABLE, EvidenceAttachReason.UNAVAILABLE],
  [BankAccountProblemType.EVIDENCE_RETENTION_MISMATCH, EvidenceAttachReason.RETENTION_MISMATCH],
  [BankAccountProblemType.EVIDENCE_ALREADY_ATTACHED, EvidenceAttachReason.ALREADY_ATTACHED],
  [BankAccountProblemType.EVIDENCE_ATTACHED_ELSEWHERE, EvidenceAttachReason.ATTACHED_ELSEWHERE],
]);

const STATUS_REASON: ReadonlyMap<number, EvidenceAttachReason> = new Map([
  [HttpStatus.UNAUTHORIZED, EvidenceAttachReason.SIGNED_OUT],
  [HttpStatus.FORBIDDEN, EvidenceAttachReason.DENIED],
]);

/** `gone` on the upload is an expired intent; on the attach, the erasure ledger's override. */
const GONE = DocumentProblemType.GONE;

/** A proxy that answered for a server it lost: the request may have been applied behind it. */
const GATEWAY_STATUSES: ReadonlySet<number> = new Set([
  HttpStatus.BAD_GATEWAY,
  HttpStatus.SERVICE_UNAVAILABLE,
  HttpStatus.GATEWAY_TIMEOUT,
]);

/** The Documents refusals after which the same file can simply be sent again. */
const RETRYABLE_UPLOAD_TYPES: ReadonlySet<string> = new Set([
  DocumentProblemType.GONE,
  DocumentProblemType.LENGTH_REQUIRED,
  DocumentProblemType.CONTENT_LENGTH_MISMATCH,
  DocumentProblemType.ABORTED_UPLOAD,
  DocumentProblemType.UPLOAD_IN_PROGRESS,
]);

/**
 * The server gave up on a body that stopped arriving. It answers a bare 408 in place of the
 * application's own `aborted-upload`, and nothing was filed.
 */
function isStalledUpload(problem: ProblemDetails, stage: EvidenceAttachStage): boolean {
  return stage === EvidenceAttachStage.UPLOAD && problem.status === HttpStatus.REQUEST_TIMEOUT;
}

function isTransportUnknown(problem: ProblemDetails): boolean {
  return problem.type === NETWORK_ERROR || problem.type === REQUEST_TIMEOUT;
}

/**
 * The server answered success and only its body failed the client's guard: the write it reports
 * committed, so the client must not say it did not happen.
 */
function isUnreadableSuccess(problem: ProblemDetails): boolean {
  return (
    problem.type === MALFORMED_RESPONSE_ENVELOPE && problem.status >= 200 && problem.status < 300
  );
}

function isServerError(problem: ProblemDetails): boolean {
  return problem.status >= HttpStatus.INTERNAL_SERVER_ERROR;
}

/**
 * True when the client cannot know whether the step took effect. An upload is unknown only once its
 * body had started — a declare that never answered filed nothing — and only for a lost connection,
 * a timeout or a gateway answer; a 500 from the application itself expired the upload. An attach is
 * unknown on a lost connection, a timeout or any 5xx: its transaction may have committed. At both
 * stages a 2xx whose body failed the guard is unknown too — the write committed, and only the
 * answer could not be read (at the upload, once the body had started).
 */
export function isEvidenceOutcomeUnknown(
  problem: ProblemDetails,
  context: EvidenceFailureContext,
): boolean {
  if (context.stage === EvidenceAttachStage.UPLOAD) {
    return (
      context.contentSent &&
      (isTransportUnknown(problem) ||
        GATEWAY_STATUSES.has(problem.status) ||
        isUnreadableSuccess(problem))
    );
  }
  return isTransportUnknown(problem) || isServerError(problem) || isUnreadableSuccess(problem);
}

/**
 * True when repeating the failed step is worth offering. An upload is repeated only when it is known
 * to have filed nothing — never blind, since a second upload of a filed original would leave an
 * unattached copy. An attach is repeated with the same document, so it is safe even when unknown.
 */
export function isEvidenceRetryable(
  problem: ProblemDetails,
  context: EvidenceFailureContext,
): boolean {
  if (isEvidenceOutcomeUnknown(problem, context)) {
    return context.stage === EvidenceAttachStage.ATTACH;
  }
  const transient =
    isTransportUnknown(problem) ||
    isServerError(problem) ||
    problem.status === HttpStatus.TOO_MANY_REQUESTS ||
    problem.type === GONE;
  if (context.stage === EvidenceAttachStage.ATTACH) return transient;
  return (
    transient || isStalledUpload(problem, context.stage) || RETRYABLE_UPLOAD_TYPES.has(problem.type)
  );
}

/**
 * Why a failed step failed, routed on the Problem Details `type`; status only for the outcomes whose
 * `type` is not these routes' to own. It says what went wrong; what became of the file is a separate
 * question, so a sentence written from it promises no retry the surface may not offer.
 */
export function evidenceAttachProblemReason(
  problem: ProblemDetails,
  stage: EvidenceAttachStage,
): EvidenceAttachReason {
  const byType = EVIDENCE_TYPE_REASON.get(problem.type);
  if (byType !== undefined) return byType;
  if (stage === EvidenceAttachStage.ATTACH && problem.type === GONE) {
    return EvidenceAttachReason.READ_ONLY;
  }
  if (isStalledUpload(problem, stage)) return EvidenceAttachReason.INTERRUPTED;
  return (
    documentUploadProblemReason(problem) ??
    STATUS_REASON.get(problem.status) ??
    (stage === EvidenceAttachStage.UPLOAD
      ? EvidenceAttachReason.NOT_UPLOADED
      : EvidenceAttachReason.NOT_ATTACHED)
  );
}

/** The number of live documents a `bank-account-has-live-evidence` refusal counts, if it says. */
export function liveDocumentsOf(problem: ProblemDetails): number | null {
  const value = problem.liveDocuments;
  return typeof value === "number" && Number.isInteger(value) && value >= 0 ? value : null;
}
