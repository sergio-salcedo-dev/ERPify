"use client";

import { useTranslations } from "next-intl";
import { KeysetPagination, type KeysetPaginationLabels } from "@/components/erpify";
import { USERS_PAGE_SIZE_OPTIONS, type UsersPageSize } from "../_lib/paginate";

interface UsersPaginationProps {
  pageSize: UsersPageSize;
  hasPrev: boolean;
  hasNext: boolean;
  onPrev: () => void;
  onNext: () => void;
  onPageSizeChange: (next: UsersPageSize) => void;
}

export function UsersPagination(props: Readonly<UsersPaginationProps>) {
  const t = useTranslations("users");
  const labels: KeysetPaginationLabels = {
    nav: t("pages.label"),
    pageSize: t("pages.size"),
    prev: { text: t("pages.prev"), label: t("pages.prevHint") },
    next: { text: t("pages.next"), label: t("pages.nextHint") },
  };
  return (
    <KeysetPagination<UsersPageSize>
      testId="users-pagination"
      labels={labels}
      pageSizeOptions={USERS_PAGE_SIZE_OPTIONS}
      {...props}
    />
  );
}
