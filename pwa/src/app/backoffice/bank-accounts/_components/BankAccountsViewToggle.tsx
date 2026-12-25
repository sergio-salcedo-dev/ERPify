"use client";

import { useTranslations } from "next-intl";
import { ResourceViewToggle, type ResourceView } from "@/components/erpify";

export type BankAccountsView = ResourceView;

interface BankAccountsViewToggleProps {
  view: BankAccountsView;
  onViewChange: (next: BankAccountsView) => void;
}

export function BankAccountsViewToggle({
  view,
  onViewChange,
}: Readonly<BankAccountsViewToggleProps>) {
  const t = useTranslations("bankAccounts");
  return (
    <ResourceViewToggle
      view={view}
      onViewChange={onViewChange}
      ariaLabel={t("list.view")}
      testIdPrefix="bank-accounts-list"
    />
  );
}
