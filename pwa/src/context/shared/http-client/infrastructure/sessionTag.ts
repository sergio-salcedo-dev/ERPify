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

/** The next request says nothing about a session, so it is answered for the one the browser holds. */
export function forgetSessionTag(): void {
  sessionTag = null;
}

const askers = new Set<() => void>();

/** Calls `ask` when this page learns that the session it knew is not the browser's any more, and stays on screen. */
export function onSessionLeftBehind(ask: () => void): () => void {
  askers.add(ask);
  return () => {
    askers.delete(ask);
  };
}

/** For a page that goes on whoever is signed in: it forgets the session it knew and asks who there is now. */
export function askWhoIsSignedIn(): void {
  forgetSessionTag();
  askers.forEach((ask) => ask());
}
