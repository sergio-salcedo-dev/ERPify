"use client";

import { useTranslations } from "next-intl";
import { MutationError } from "@/components/erpify";
import type { ProblemDetails } from "@/context/shared/error/domain/ProblemDetails";
import { mayHaveSwitched } from "../../domain/organizationSwitchOutcome";

export function OrganizationSwitchError({
  problem,
  onDismiss,
  testId,
  className,
}: Readonly<{
  problem: ProblemDetails;
  onDismiss: () => void;
  testId: string;
  className?: string;
}>) {
  const t = useTranslations("shell.organization");
  return (
    <MutationError
      problem={problem}
      words={mayHaveSwitched(problem) ? { title: t("unconfirmed") } : undefined}
      onDismiss={onDismiss}
      testId={testId}
      className={className}
    />
  );
}
