"use client";

import { useTranslations } from "next-intl";
import { KeysetPagination, type KeysetPaginationLabels } from "@/components/erpify";
import { BANK_ACCOUNTS_PAGE_SIZE_OPTIONS, type BankAccountsPageSize } from "../_lib/paginate";

interface BankAccountsPaginationProps {
  pageSize: BankAccountsPageSize;
  hasPrev: boolean;
  hasNext: boolean;
  onPrev: () => void;
  onNext: () => void;
  onPageSizeChange: (next: BankAccountsPageSize) => void;
}

export function BankAccountsPagination(props: Readonly<BankAccountsPaginationProps>) {
  const t = useTranslations("bankAccounts");
  const labels: KeysetPaginationLabels = {
    nav: t("pagination.label"),
    pageSize: t("pagination.pageSize"),
    prev: { text: t("pagination.previous"), label: t("pagination.previousName") },
    next: { text: t("pagination.next"), label: t("pagination.nextName") },
  };
  return (
    <KeysetPagination<BankAccountsPageSize>
      testId="bank-accounts-pagination"
      labels={labels}
      pageSizeOptions={BANK_ACCOUNTS_PAGE_SIZE_OPTIONS}
      {...props}
    />
  );
}
