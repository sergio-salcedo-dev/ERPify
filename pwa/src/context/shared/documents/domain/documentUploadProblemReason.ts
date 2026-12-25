import type { ProblemDetails } from "@/context/shared/error/domain/ProblemDetails";
import { NETWORK_ERROR, REQUEST_TIMEOUT } from "@/context/shared/http-client/domain/HttpClient";
import { HttpStatus } from "@/context/shared/http-client/domain/HttpStatus";
import { DocumentProblemType } from "./DocumentProblemType";

/** Why an evidence upload failed, as far as its two routes tell. The sentence is the surface's. */
export const DocumentUploadReason = {
  EXPIRED: "expired",
  LENGTH_REQUIRED: "length-required",
  SIZE_CHANGED: "size-changed",
  NAME_REFUSED: "name-refused",
  INTERRUPTED: "interrupted",
  IN_PROGRESS: "in-progress",
  CLASH: "clash",
  OFFLINE: "offline",
  TIMED_OUT: "timed-out",
  SIZE_RANGE: "size-range",
  THROTTLED: "throttled",
} as const;

export type DocumentUploadReason = (typeof DocumentUploadReason)[keyof typeof DocumentUploadReason];

const DOCUMENT_TYPE_REASON: Record<DocumentProblemType, DocumentUploadReason> = {
  [DocumentProblemType.GONE]: DocumentUploadReason.EXPIRED,
  [DocumentProblemType.LENGTH_REQUIRED]: DocumentUploadReason.LENGTH_REQUIRED,
  [DocumentProblemType.CONTENT_LENGTH_MISMATCH]: DocumentUploadReason.SIZE_CHANGED,
  [DocumentProblemType.INVALID_FILENAME]: DocumentUploadReason.NAME_REFUSED,
  [DocumentProblemType.ABORTED_UPLOAD]: DocumentUploadReason.INTERRUPTED,
  [DocumentProblemType.UPLOAD_IN_PROGRESS]: DocumentUploadReason.IN_PROGRESS,
  [DocumentProblemType.IDEMPOTENCY_KEY_CONFLICT]: DocumentUploadReason.CLASH,
};

const CLIENT_TYPE_REASON: ReadonlyMap<string, DocumentUploadReason> = new Map([
  [NETWORK_ERROR, DocumentUploadReason.OFFLINE],
  [REQUEST_TIMEOUT, DocumentUploadReason.TIMED_OUT],
  ["validation-failed", DocumentUploadReason.SIZE_RANGE],
]);

function isDocumentProblemType(type: string): type is DocumentProblemType {
  return (Object.values(DocumentProblemType) as string[]).includes(type);
}

/**
 * Why an evidence upload failed (either step), or `null` when the problem is not one these routes
 * produce — so a consumer can fall through to its own mapping. Routed on `type`; only the throttle,
 * whose `type` is shared, is read by status.
 */
export function documentUploadProblemReason(problem: ProblemDetails): DocumentUploadReason | null {
  if (isDocumentProblemType(problem.type)) return DOCUMENT_TYPE_REASON[problem.type];
  const byType = CLIENT_TYPE_REASON.get(problem.type);
  if (byType !== undefined) return byType;
  return problem.status === HttpStatus.TOO_MANY_REQUESTS ? DocumentUploadReason.THROTTLED : null;
}
