import { claimDeparture, DepartureReason, releaseDeparture } from "../application/departure";
import { safeInternalPath } from "../domain/safeInternalPath";
import { hardNavigate } from "./hardNavigate";
import { Routes } from "@/context/shared/routing/domain/Routes";

/**
 * Loads the page again because the browser's session is no longer the one it was drawn for. The query stays behind: a
 * cursor or a filter may name a record of the organization that was left.
 */
export function reloadForMovedSession(): void {
  if (!claimDeparture(DepartureReason.SESSION_MOVED)) return;
  hardNavigate(safeInternalPath(globalThis.location.pathname, Routes.BACKOFFICE), releaseDeparture);
}
