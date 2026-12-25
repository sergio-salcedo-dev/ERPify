import { useTranslations } from "next-intl";
import type { SurfaceWords } from "@/components/erpify";
import { BankAccountProblemType } from "@/context/backoffice/bankaccount/domain/BankAccountProblemType";
import { liveDocumentsOf } from "@/context/backoffice/bankaccount/domain/evidenceProblemReason";
import type { ProblemDetails } from "@/context/shared/error/domain/ProblemDetails";

/**
 * A delete refused because the account still holds live evidence speaks the remedy in the reader's
 * language — the count the server reports, and that each document has to be erased first, for its
 * real reason, by an administrator through Documents. It deliberately does not point at the Evidence
 * section's Erase: that is only for a document filed by mistake, and an account whose proof is
 * genuine is not one to delete by erasing it. Every other refusal keeps its own words.
 */
export function useDeleteRefusalWords(problem: ProblemDetails | null): SurfaceWords | undefined {
  const t = useTranslations("bankAccounts");
  if (problem?.type !== BankAccountProblemType.HAS_LIVE_EVIDENCE) return undefined;
  const count = liveDocumentsOf(problem);
  return {
    title: count === null ? t("liveEvidence.unknown") : t("liveEvidence.counted", { count }),
    detail: t("liveEvidence.detail"),
  };
}
