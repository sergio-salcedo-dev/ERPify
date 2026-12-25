"use client";

import type { ComponentProps } from "react";
import { FormField, OneTimeCodeInput } from "@/components/erpify";
import { useSurfaceTranslations } from "@/context/shared/i18n/infrastructure/ui/useSurfaceTranslations";

type CodeInputProps = Omit<ComponentProps<typeof OneTimeCodeInput>, "id">;

interface SecondFactorCodeFieldProps extends CodeInputProps {
  /** The RHF error message for the field, shown under it and kept until the next submit. */
  error?: string;
  /** The language `error` is written in where it is not the surface's. */
  errorLang?: string;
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
  errorLang,
  label,
  helper,
  testId,
  ...inputProps
}: Readonly<SecondFactorCodeFieldProps>) {
  const t = useSurfaceTranslations("components");
  return (
    <FormField
      name="code"
      label={label ?? t("proof.code")}
      required
      error={error}
      errorLang={errorLang}
      helper={helper ?? t("proof.codeHint")}
    >
      <OneTimeCodeInput {...inputProps} data-testid={testId} />
    </FormField>
  );
}
