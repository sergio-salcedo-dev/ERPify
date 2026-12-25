"use client";

import { useTranslations } from "next-intl";
import { KeysetPagination } from "@/components/erpify";
import {
  AUDIT_PAGE_SIZE_OPTIONS,
  type AuditPageSize,
} from "@/app/backoffice/audit/_lib/auditPaginate";

interface AuditPaginationProps {
  pageSize: AuditPageSize;
  hasPrev: boolean;
  hasNext: boolean;
  onPrev: () => void;
  onNext: () => void;
  onPageSizeChange: (next: AuditPageSize) => void;
}

export function AuditPagination(props: Readonly<AuditPaginationProps>) {
  const t = useTranslations("audit");
  return (
    <KeysetPagination<AuditPageSize>
      testId="audit-pagination"
      labels={{
        nav: t("pagination.nav"),
        pageSize: t("pagination.pageSize"),
        prev: { text: t("pagination.previous"), label: t("pagination.previousPage") },
        next: { text: t("pagination.next"), label: t("pagination.nextPage") },
      }}
      pageSizeOptions={AUDIT_PAGE_SIZE_OPTIONS}
      {...props}
    />
  );
}
