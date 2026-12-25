"use client";

import { useTranslations } from "next-intl";
import { Search } from "lucide-react";
import { Button } from "@/components/ui/button";

interface BankAccountsEmptyFilteredProps {
  onReset: () => void;
}

/**
 * Shown when accounts exist but the active filters match none of them. Styled
 * distinctly (dashed border + muted background + search icon) so it reads as a
 * filtered-to-zero state rather than a data card or the first-run empty state.
 */
export function BankAccountsEmptyFiltered({ onReset }: Readonly<BankAccountsEmptyFilteredProps>) {
  const t = useTranslations("bankAccounts");
  return (
    <section
      className="bank-accounts-list__empty-filtered border-border bg-muted/30 flex flex-col items-center gap-3 rounded-md border border-dashed p-8 text-center"
      data-testid="bank-accounts-list__empty-filtered"
    >
      <Search className="text-muted-foreground size-6" aria-hidden="true" />
      <div>
        <h2
          className="text-foreground text-base font-medium"
          data-testid="bank-accounts-list__empty-filtered-heading"
        >
          {t("list.noMatchHeading")}
        </h2>
        <p
          className="text-muted-foreground mt-1 text-sm"
          data-testid="bank-accounts-list__empty-filtered-description"
        >
          {t("list.noMatchDescription")}
        </p>
      </div>
      <Button
        type="button"
        variant="outline"
        size="sm"
        className="mt-1"
        onClick={onReset}
        title={t("filters.clearName")}
        aria-label={t("filters.clearName")}
        data-testid="bank-accounts-list__reset-filters"
      >
        {t("filters.clear")}
      </Button>
    </section>
  );
}
