"use client";

import { useDateTimeProvider } from "@/context/shared/date-time-provider/infrastructure/useDateTimeProvider";

/**
 * How long ago something happened, as a table cell writes it: the short distance on one line, with
 * the exact local instant in the `title`. Its phrases fit the `w-32` date column in every language.
 */
export function RelativeDate({ iso, testId }: Readonly<{ iso: string; testId?: string }>) {
  const dates = useDateTimeProvider();
  return (
    <span
      className="whitespace-nowrap tabular-nums"
      title={dates.formatIsoToLocalDateTime(iso)}
      data-testid={testId}
    >
      {dates.formatIsoToShortRelative(iso)}
    </span>
  );
}
