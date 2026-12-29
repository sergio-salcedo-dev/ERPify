"use client";

import { useSyncExternalStore } from "react";
import { isMoveHeld, subscribeToHeldMove } from "./heldMove";

/** Whether this page waits, with something unsaved, to be loaded again for the session the browser has now. */
export function useHeldMove(): boolean {
  return useSyncExternalStore(subscribeToHeldMove, isMoveHeld, () => false);
}
