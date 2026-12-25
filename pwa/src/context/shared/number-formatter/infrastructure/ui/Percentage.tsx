"use client";

import { useNumberFormatter } from "../useNumberFormatter";

/** A percentage in points, for a Server Component, which cannot ask for the formatter itself. */
export function Percentage({ points }: Readonly<{ points: number }>) {
  return useNumberFormatter().formatPercentage(points);
}
