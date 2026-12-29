"use client";

import { useEffect, useEffectEvent } from "react";
import { registerUnsavedWork } from "./unsavedWork";

/** Answers for this component while it is mounted: `true` when leaving the page would lose what it holds. */
export function useUnsavedWork(isThereAny: boolean): void {
  const answer = useEffectEvent(() => isThereAny);
  useEffect(() => registerUnsavedWork(() => answer()), []);
}
