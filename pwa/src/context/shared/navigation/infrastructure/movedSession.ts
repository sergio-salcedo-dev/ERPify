import { claimDeparture, DepartureReason, releaseDeparture } from "../application/departure";
import { holdMove, isMoveHeld } from "../application/heldMove";
import { hasUnsavedWork } from "../application/unsavedWork";
import { isInBackOffice } from "../domain/backOfficePath";
import { safeInternalPath } from "../domain/safeInternalPath";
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

/** Keeps the page, and says so on it, while loading it again would lose something. Only the back office can say so. */
export function holdForMovedSession(): boolean {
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

/**
 * The browser's session is no longer the one this page was drawn for. Loads the page again, unless that would lose
 * something: then the page stays, says so, and the person decides when.
 */
export function reloadForMovedSession(
  reason: DepartureReason = DepartureReason.SESSION_MOVED,
): void {
  if (globalThis.window === undefined) return;
  if (!holdForMovedSession()) loadForMovedSession(undefined, reason);
}

/** Whether the page was promised to stay until the person loads it again. */
export function waitsForThePerson(): boolean {
  return isMoveHeld() && hasUnsavedWork();
}
