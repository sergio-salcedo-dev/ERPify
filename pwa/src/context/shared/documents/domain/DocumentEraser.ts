import type { PasswordProof } from "@/context/shared/access/domain/PasswordProof";

/** The container key the {@link DocumentEraser} port is bound under. */
export const DOCUMENT_ERASER_KEY = "DocumentEraser";

/**
 * Why an operator erases a document — the API's closed `ErasureReason` vocabulary, never free text,
 * so a report can count them.
 */
export const ErasureReason = {
  DATA_SUBJECT_REQUEST: "data_subject_request",
  LEGAL_OBLIGATION: "legal_obligation",
  UPLOADED_IN_ERROR: "uploaded_in_error",
  RETENTION_EXPIRED: "retention_expired",
} as const;

export type ErasureReason = (typeof ErasureReason)[keyof typeof ErasureReason];

/**
 * RFC 9457 `type` values the erase route mints. Its other outcomes reuse types other routes mint
 * (`invalid-current-password`, `validation-failed`, `rate-limited`, `invalid-uuid`, `forbidden`).
 */
export const DocumentErasureProblemType = {
  /** The document does not exist (404). */
  NOT_FOUND: "document-not-found",
  /** The erasure ledger entry could not be made durable, so nothing was erased (503). */
  LEDGER_UNAVAILABLE: "erasure-ledger-unavailable",
  /** The ledger write timed out or the transaction failed after it: it may still complete (503). */
  OUTCOME_UNKNOWN: "erasure-outcome-unknown",
} as const;

/**
 * Port for erasing a document for good: the server destroys its key, so the original can never be
 * read again, not even from a backup. The CALLER's current password — and the code of the caller's enabled second
 * factor, when it holds one — travels with the request, so a borrowed session cannot erase anything; it is passed
 * through and never kept, logged or echoed.
 * Erasing an already-erased document succeeds and changes nothing. Rejections surface as the
 * transport's `HttpError`.
 */
export interface DocumentEraser {
  erase(documentId: string, reason: ErasureReason, proof: PasswordProof): Promise<void>;
}
