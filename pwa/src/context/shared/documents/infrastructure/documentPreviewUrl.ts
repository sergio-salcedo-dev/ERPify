import { safeHref } from "@/context/shared/navigation/domain/safeHref";
import { API_ENDPOINTS } from "@/context/shared/http-client/infrastructure/ApiEndpoints";

/** The API previews the first pages only; a later page has none. */
export const LAST_PREVIEW_PAGE = 10;

function apiBase(): string {
  return (process.env.NEXT_PUBLIC_API_BASE_URL?.trim() ?? "").replace(/\/$/, "");
}

/**
 * Whether a filed original can have a page preview, judged by its opened name: the API renders PDFs
 * only. A name that does not open (`null`) is not offered one; the API decides by content, so this
 * only keeps a link off documents that would answer `preview-unavailable`.
 */
export function isPreviewable(documentName: string | null | undefined): boolean {
  return typeof documentName === "string" && /\.pdf$/i.test(documentName.trim());
}

/**
 * The URL a preview link opens: the audited Documents preview route plus the id and the page
 * (encoded by the registry). Every view writes an audit row and the first one renders the page, so
 * a caller links to it and never loads it unasked. `null` when no id is held, the page is not a
 * whole number from 1 to {@link LAST_PREVIEW_PAGE}, or the composed value fails {@link safeHref}.
 */
export function documentPreviewUrl(
  documentId: string | null | undefined,
  page: number = 1,
): string | null {
  if (typeof documentId !== "string" || documentId.trim() === "") return null;
  if (!Number.isInteger(page) || page < 1 || page > LAST_PREVIEW_PAGE) return null;
  const url = safeHref(`${apiBase()}${API_ENDPOINTS.DOCUMENTS.PREVIEW(documentId, page)}`, "");
  return url === "" ? null : url;
}

/**
 * The back-office page that shows a preview: the id is encoded into the path, the page travels as
 * `?page=` past the first. Evidence lists link here rather than to the API route, so a page that
 * cannot be shown is explained on a page of the application instead of as a raw error body. `null`
 * on the same inputs {@link documentPreviewUrl} refuses.
 */
export function documentPreviewPagePath(
  documentId: string | null | undefined,
  page: number = 1,
): string | null {
  if (typeof documentId !== "string" || documentId.trim() === "") return null;
  if (!Number.isInteger(page) || page < 1 || page > LAST_PREVIEW_PAGE) return null;
  const path = `/backoffice/documents/${encodeURIComponent(documentId)}/preview`;
  const url = safeHref(page === 1 ? path : `${path}?page=${page}`, "");
  return url === "" ? null : url;
}

/** The page a `?page=` value asks for: a whole number in range, or the first page for anything else. */
export function previewPageOf(value: string | null | undefined): number {
  if (typeof value !== "string" || !/^[1-9]\d?$/.test(value)) return 1;
  const page = Number(value);
  return page <= LAST_PREVIEW_PAGE ? page : 1;
}
