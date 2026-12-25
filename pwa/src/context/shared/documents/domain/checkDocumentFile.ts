import { isKeepableFilename } from "./checkOriginalFilename";
import { MAX_DOCUMENT_BYTES } from "./documentLimits";

export const DocumentFileRefusal = {
  EMPTY: "empty",
  TOO_LARGE: "too-large",
  INVALID_NAME: "invalid-name",
} as const;

export type DocumentFileRefusal = (typeof DocumentFileRefusal)[keyof typeof DocumentFileRefusal];

export type DocumentFileCheck =
  { readonly ok: true } | { readonly ok: false; readonly reason: DocumentFileRefusal };

/**
 * A check made before anything is declared: an empty file, one over the cap and one whose name the
 * server is certain to refuse (see {@link isKeepableFilename}) are refused at once, so nothing is
 * reserved on the server for an upload certain to fail. Nothing is truncated, and no
 * format is judged — an evidence original is kept byte for byte whatever it is.
 */
export function checkDocumentFile(file: Pick<File, "size" | "name">): DocumentFileCheck {
  if (!isKeepableFilename(file.name)) {
    return { ok: false, reason: DocumentFileRefusal.INVALID_NAME };
  }
  if (file.size === 0) {
    return { ok: false, reason: DocumentFileRefusal.EMPTY };
  }
  if (file.size > MAX_DOCUMENT_BYTES) {
    return { ok: false, reason: DocumentFileRefusal.TOO_LARGE };
  }
  return { ok: true };
}
