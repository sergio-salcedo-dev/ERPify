"use client";

import type { ComponentProps } from "react";
import { FormField, OneTimeCodeInput } from "@/components/erpify";
import { SurfaceLanguage } from "@/context/shared/i18n/infrastructure/ui/SurfaceLanguage";

const DEFAULT_LABEL = "Authentication code";
const DEFAULT_HELPER =
  "The 6-digit code from your authenticator app, or one of your recovery codes. A recovery code works once.";

type CodeInputProps = Omit<ComponentProps<typeof OneTimeCodeInput>, "id">;

interface SecondFactorCodeFieldProps extends CodeInputProps {
  /** The form state's error for the field, shown under it and kept until the next submit. */
  error?: ComponentProps<typeof FormField>["error"];
  label?: string;
  helper?: string;
  /** The field's QA address; the consumer owns the surface. */
  testId: string;
}

/**
 * The code a second step or a re-proof asks for, wrapped in the form field every other credential uses so its label,
 * helper and error are wired to the input the same way. Spread the RHF registration into it: the value lives in the
 * owning form's state and nowhere else.
 */
export function SecondFactorCodeField({
  error,
  label = DEFAULT_LABEL,
  helper = DEFAULT_HELPER,
  testId,
  ...inputProps
}: Readonly<SecondFactorCodeFieldProps>) {
  return (
    <SurfaceLanguage lang="en">
      <FormField name="code" label={label} required error={error} helper={helper}>
        <OneTimeCodeInput {...inputProps} data-testid={testId} />
      </FormField>
    </SurfaceLanguage>
  );
}
