"use client";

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

const PAGINATION_LABELS: KeysetPaginationLabels = {
  nav: "Members pagination",
  pageSize: "Items per page",
  prev: { text: "Prev", label: "Previous page" },
  next: { text: "Next", label: "Next page" },
};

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

/** The member list with its loading, empty and error states and its keyset pagination. */
export function OrganizationMembers() {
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
          onClick={list.reload}
          title="Retry loading the members"
          aria-label="Retry loading the members"
          data-testid="organization-members__retry"
        >
          Retry
        </Button>
      }
      emptyVariant="first-run"
      emptyHeading="No members yet"
      emptyDescription="Members appear here once they are invited."
    >
      {(members) => (
        <>
          <OrganizationMembersTable members={members} />
          <KeysetPagination<MembersPageSize>
            testId="organization-members-pagination"
            labels={PAGINATION_LABELS}
            pageSizeOptions={MEMBERS_PAGE_SIZE_OPTIONS}
            pageSize={isMembersPageSize(list.pageSize) ? list.pageSize : MEMBERS_PAGE_SIZE_DEFAULT}
            hasPrev={list.hasPrev}
            hasNext={list.hasNext}
            onPrev={list.goPrev}
            onNext={list.goNext}
            onPageSizeChange={list.setPageSize}
          />
        </>
      )}
    </AsyncBoundary>
  );
}
