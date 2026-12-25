import { useMemo } from "react";
import { useLocale, useTranslations } from "next-intl";
import { BankAccountProblemType } from "@/context/backoffice/bankaccount/domain/BankAccountProblemType";
import { liveDocumentsOf } from "@/context/backoffice/bankaccount/domain/evidenceProblemReason";
import type { ProblemDetails } from "@/context/shared/error/domain/ProblemDetails";
import type { Locale } from "@/context/shared/i18n/domain/Locale";

/** A refused delete as it is shown; `lang` is absent when the server's own words are shown. */
export interface DeleteRefusal {
  readonly problem: ProblemDetails;
  readonly lang?: Locale;
}

/**
 * A delete refused because the account still holds live evidence speaks the remedy in the reader's
 * language — the count the server reports, and that each document has to be erased first, for its
 * real reason, by an administrator through Documents. It deliberately does not point at the Evidence
 * section's Erase: that is only for a document filed by mistake, and an account whose proof is
 * genuine is not one to delete by erasing it. Every other refusal is rendered as the server sent it.
 *
 * Stable per problem: MutationError refocuses whenever its problem changes identity.
 */
export function useDeleteRefusal(problem: ProblemDetails | null): DeleteRefusal | null {
  const t = useTranslations("bankAccounts");
  const lang = useLocale();
  return useMemo(() => {
    if (problem === null) return null;
    if (problem.type !== BankAccountProblemType.HAS_LIVE_EVIDENCE) return { problem };
    const count = liveDocumentsOf(problem);
    return {
      problem: {
        ...problem,
        title: count === null ? t("liveEvidence.unknown") : t("liveEvidence.counted", { count }),
        detail: t("liveEvidence.detail"),
      },
      lang,
    };
  }, [problem, t, lang]);
}
