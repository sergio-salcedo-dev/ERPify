"use client";

import type { ChangeEvent } from "react";
import type { ProblemViolation } from "@/context/shared/error/domain/ProblemDetails";
import { Input } from "@/components/ui/input";
import { useDateTimeProvider } from "@/context/shared/date-time-provider/infrastructure/useDateTimeProvider";
import { FormField } from "./FormField";

export const DD_MM_YYYY_PATTERN = String.raw`\d{2}/\d{2}/\d{4}`;
/** A day past the twelfth, so the example cannot be read month first. */
const EXAMPLE_DATE = new Date(2026, 3, 15);

export interface DateFieldProps {
  /** `id`/`name` shared between the FormField label and the input. */
  name: string;
  /** Visible label. The component appends the format hint, e.g. `(dd/mm/yyyy)`, by default. */
  label: string;
  value: string;
  onChange: (next: string) => void;
  /** Pass `false` to suppress the appended format hint after the label. */
  appendFormatHint?: boolean;
  required?: boolean;
  helper?: string;
  error?: string;
  violations?: ProblemViolation[];
  testId?: string;
  /** Placeholder; defaults to the format hint. */
  placeholder?: string;
  /** Tooltip shown on hover; defaults to the format hint and an example. */
  title?: string;
  className?: string;
  /** Forwarded to the underlying input. */
  autoComplete?: string;
}

/**
 * `DateField` is the canonical dd/mm/yyyy text input used across entities
 * (banks, customers, invoices…). It pairs with the date helpers on the
 * shared `DateTimeProvider` (`parseDdMmYyyy` /
 * `parseDdMmYyyyToStartTimestamp` / `parseDdMmYyyyToEndTimestamp`).
 *
 * The hint, the placeholder and the tooltip name the format in the language of the surface. The format
 * itself is day first in both, so what is typed parses alike whatever the language.
 *
 * The input is intentionally `<input type="text">` rather than `type="date"`
 * so the visible format is dd/mm/yyyy on every browser/locale; native date
 * pickers ignore the value's display format.
 */
export function DateField({
  name,
  label,
  value,
  onChange,
  appendFormatHint = true,
  required,
  helper,
  error,
  violations,
  testId,
  placeholder,
  title,
  className,
  autoComplete = "off",
}: Readonly<DateFieldProps>) {
  const dates = useDateTimeProvider();
  const hint = dates.dateInputHint();
  const composedLabel = appendFormatHint ? `${label} (${hint})` : label;

  function handleChange(event: ChangeEvent<HTMLInputElement>): void {
    onChange(event.target.value);
  }

  return (
    <FormField
      name={name}
      label={composedLabel}
      required={required}
      helper={helper}
      error={error}
      violations={violations}
    >
      <Input
        type="text"
        inputMode="numeric"
        value={value}
        onChange={handleChange}
        placeholder={placeholder ?? hint}
        pattern={DD_MM_YYYY_PATTERN}
        autoComplete={autoComplete}
        title={title ?? `${hint} (${dates.formatToDate(EXAMPLE_DATE)})`}
        className={className}
        data-testid={testId}
      />
    </FormField>
  );
}
