"use client";

import { useTranslations } from "next-intl";
import { KeysetPagination, type KeysetPaginationLabels } from "@/components/erpify";
import { BANKS_PAGE_SIZE_OPTIONS, type BanksPageSize } from "../_lib/paginate";

interface BanksPaginationProps {
  pageSize: BanksPageSize;
  hasPrev: boolean;
  hasNext: boolean;
  onPrev: () => void;
  onNext: () => void;
  onPageSizeChange: (next: BanksPageSize) => void;
}

export function BanksPagination(props: Readonly<BanksPaginationProps>) {
  const t = useTranslations("banks");
  const labels: KeysetPaginationLabels = {
    nav: t("pagination.label"),
    pageSize: t("pagination.pageSize"),
    prev: { text: t("pagination.previous"), label: t("pagination.previousName") },
    next: { text: t("pagination.next"), label: t("pagination.nextName") },
  };
  return (
    <KeysetPagination<BanksPageSize>
      testId="banks-pagination"
      labels={labels}
      pageSizeOptions={BANKS_PAGE_SIZE_OPTIONS}
      {...props}
    />
  );
}
