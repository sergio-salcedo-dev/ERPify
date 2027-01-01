"use client";

import type { RefObject } from "react";
import { useTranslations } from "next-intl";
import { cn } from "@/components/cn";
import { AsyncBoundary, KeysetPagination, type KeysetPaginationLabels } from "@/components/erpify";
import { Button } from "@/components/ui/button";
import { useOrganizationMembers } from "@/context/backoffice/organization/application/useOrganizationMembers";
import {
  MEMBERS_PAGE_SIZE_DEFAULT,
  MEMBERS_PAGE_SIZE_OPTIONS,
  isMembersPageSize,
  type MembersPageSize,
} from "../_lib/paginate";
import { OrganizationMembersTable } from "./OrganizationMembersTable";

function MembersSkeleton() {
  return (
    <div
      className="organization-members__skeleton border-border flex flex-col gap-2 rounded-lg border p-3"
      data-testid="organization-members__skeleton"
    >
      <div className="bg-muted h-8 animate-pulse rounded" />
      <div className="bg-muted h-8 animate-pulse rounded" />
      <div className="bg-muted h-8 animate-pulse rounded" />
    </div>
  );
}

/**
 * The member list with its loading, empty and error states and its keyset pagination. `sectionRef` is the
 * section it is in, which takes the focus of a retry: the button leaves with the error it answers.
 */
export function OrganizationMembers({
  sectionRef,
}: Readonly<{ sectionRef: RefObject<HTMLElement | null> }>) {
  const t = useTranslations("organization");
  const labels: KeysetPaginationLabels = {
    nav: t("pages.label"),
    pageSize: t("pages.size"),
    prev: { text: t("pages.prev"), label: t("pages.prevHint") },
    next: { text: t("pages.next"), label: t("pages.nextHint") },
  };
  const list = useOrganizationMembers(MEMBERS_PAGE_SIZE_DEFAULT);

  return (
    <AsyncBoundary
      state={list.state}
      data={list.members}
      error={list.problem ?? undefined}
      loading={<MembersSkeleton />}
      errorAction={
        <Button
          type="button"
          variant="outline"
          size="sm"
          onClick={() => {
            sectionRef.current?.focus();
            list.reload();
          }}
          title={t("members.retryHint")}
          aria-label={t("members.retryHint")}
          data-testid="organization-members__retry"
        >
          {t("retry")}
        </Button>
      }
      emptyVariant="first-run"
      emptyHeading={t("members.empty")}
      emptyDescription={t("members.emptyHint")}
    >
      {(members) => (
        <div
          aria-busy={list.turning}
          className={cn(
            "organization-members__page flex flex-col gap-3 transition-opacity",
            list.turning && "opacity-60",
          )}
          data-testid="organization-members__page"
        >
          <OrganizationMembersTable members={members} />
          <KeysetPagination<MembersPageSize>
            testId="organization-members-pagination"
            labels={labels}
            pageSizeOptions={MEMBERS_PAGE_SIZE_OPTIONS}
            pageSize={isMembersPageSize(list.pageSize) ? list.pageSize : MEMBERS_PAGE_SIZE_DEFAULT}
            hasPrev={list.hasPrev}
            hasNext={list.hasNext}
            onPrev={list.goPrev}
            onNext={list.goNext}
            onPageSizeChange={list.setPageSize}
          />
        </div>
      )}
    </AsyncBoundary>
  );
}
