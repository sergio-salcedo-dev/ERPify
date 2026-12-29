"use client";

import { useTranslations } from "next-intl";
import { MutationError } from "@/components/erpify";
import type { ProblemDetails } from "@/context/shared/error/domain/ProblemDetails";

/** The statuses under which the server may have changed the organization without its answer arriving. */
function isUndecided(problem: ProblemDetails): boolean {
  return problem.status === 0 || problem.status >= 500;
}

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
      words={isUndecided(problem) ? { title: t("unconfirmed") } : undefined}
      onDismiss={onDismiss}
      testId={testId}
      className={className}
    />
  );
}
