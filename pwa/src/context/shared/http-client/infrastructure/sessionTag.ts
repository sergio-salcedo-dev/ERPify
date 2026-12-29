/**
 * The tag of the session this document was drawn for, as the server gave it: in `GET /me`, and in the header of an
 * answer that signed this document in again. Every request repeats it, so the server refuses a page left behind when
 * another tab changed the organization.
 *
 * Module memory only, and only in a browser: it belongs to one document, a reload starts without it, and a server that
 * renders for many people must not remember one of theirs.
 */
export const SESSION_TAG_HEADER = "X-Session-Tag";

/** The problem `type` of the refusal. */
export const ACTIVE_MEMBERSHIP_CHANGED = "active-membership-changed";

let sessionTag: string | null = null;

export function rememberSessionTag(tag: string | null | undefined): void {
  if (globalThis.window === undefined || !tag) return;
  sessionTag = tag;
}

export function currentSessionTag(): string | null {
  return sessionTag;
}

/** Test seam: module state outlives a test. */
export function forgetSessionTag(): void {
  sessionTag = null;
}
