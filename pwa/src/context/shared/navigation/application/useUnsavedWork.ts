"use client";

import { useEffectEvent, useLayoutEffect } from "react";
import { registerUnsavedWork } from "./unsavedWork";

/**
 * Answers for this component while it is mounted: `true` when leaving the page would lose what it holds. It registers
 * in the commit and not after the paint: an answer that ended the session in between would load the page again over a
 * credential shown once.
 */
export function useUnsavedWork(isThereAny: boolean): void {
  const answer = useEffectEvent(() => isThereAny);
  useLayoutEffect(() => registerUnsavedWork(() => answer()), []);
}
