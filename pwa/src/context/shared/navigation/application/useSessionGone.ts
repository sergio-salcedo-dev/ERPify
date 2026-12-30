"use client";

import { useSyncExternalStore } from "react";
import { isSessionGone, subscribeToHeldMove } from "./heldMove";

/** Whether this page is still on screen after the session it was drawn for ended or became another. */
export function useSessionGone(): boolean {
  return useSyncExternalStore(subscribeToHeldMove, isSessionGone, () => false);
}
