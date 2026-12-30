import {
  claimDeparture,
  currentDeparture,
  DepartureReason,
  releaseDeparture,
} from "../application/departure";
import { holdMove, isMoveHeld, noteSessionGone } from "../application/heldMove";
import { hasUnsavedWork } from "../application/unsavedWork";
import { isInBackOffice } from "../domain/backOfficePath";
import { safeInternalPath } from "../domain/safeInternalPath";
import {
  deferCredentialReplacementReload,
  hasSessionMoved,
  isReplacementUnconfirmed,
  noteSessionMoved,
} from "./credentialReplacement";
import { hardNavigate } from "./hardNavigate";
import { Routes } from "@/context/shared/routing/domain/Routes";

/**
 * The page to load again. Inside the back office its query stays behind: a cursor or a filter may name a record of the
 * organization that was left. Elsewhere the query says where to go on afterwards.
 */
export function pathForMovedSession(): string {
  const { pathname, search } = globalThis.location;
  return isInBackOffice(pathname) ? pathname : `${pathname}${search}`;
}

/**
 * The page to go on to after signing in, or after an outage: this one, as it is. Only when the session it had moved, or
 * may have, is it the one of {@link pathForMovedSession}.
 */
export function pathToReturnTo(): string {
  if (hasSessionMoved() || isReplacementUnconfirmed()) return pathForMovedSession();
  return `${globalThis.location.pathname}${globalThis.location.search}`;
}

/**
 * The page of somebody who is not signed in yet, or is about to be as somebody else. It holds what they typed, or the
 * token of a link that is in no other place, and nothing of the session the browser may hold: no answer about that
 * session is a reason to take it away.
 */
const CREDENTIAL_PAGES: ReadonlySet<string> = new Set([
  Routes.LOGIN,
  Routes.FORGOT_PASSWORD,
  Routes.RESET_PASSWORD,
  Routes.ACCEPT_INVITATION,
  Routes.RECOVERY,
]);

export function isOnACredentialPage(): boolean {
  return CREDENTIAL_PAGES.has(globalThis.location.pathname);
}

/** Whether the page was promised to stay until the person loads it again. */
export function waitsForThePerson(): boolean {
  return isMoveHeld() && hasUnsavedWork();
}

/**
 * The one rule for a page whose session ended or is another: whether it stays all the same.
 *
 * It stays while something is taking it away already. It stays while it shows a credential once, or while a change of
 * session it asked for is on its way, and `onceFree` is called when that is over. And it stays while something on it is
 * not saved, and says so, until the person loads it; only the back office can say so.
 */
export function isPageKept(onceFree: () => void): boolean {
  if (currentDeparture() !== null) return true;
  if (deferCredentialReplacementReload(onceFree)) return true;
  if (!isInBackOffice(globalThis.location.pathname) || !hasUnsavedWork()) return false;
  holdMove();
  return true;
}

/** Loads the page again for the session the browser has now, whatever is on it. */
export function loadForMovedSession(
  onStayed: () => void = () => undefined,
  reason: DepartureReason = DepartureReason.SESSION_MOVED,
): void {
  if (!claimDeparture(reason)) {
    onStayed();
    return;
  }
  hardNavigate(safeInternalPath(pathForMovedSession(), Routes.BACKOFFICE), () => {
    releaseDeparture();
    onStayed();
  });
}

/** The browser's session is not the one this page was drawn for: loads the page again, unless it is kept. */
export function reloadForMovedSession(): void {
  noteSessionMoved();
  if (isPageKept(reloadForMovedSession)) noteSessionGone();
  else loadForMovedSession();
}
