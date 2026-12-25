"use client";

import Link from "next/link";
import { useTranslations } from "next-intl";
import { DataTable, TruncatedText } from "@/components/erpify";
import type { DataTableColumn } from "@/components/erpify";
import { useDateTimeProvider } from "@/context/shared/date-time-provider/infrastructure/useDateTimeProvider";
import { safeHref } from "@/context/shared/navigation/domain/safeHref";
import type { OrganizationMember } from "@/context/backoffice/organization/domain/OrganizationMember";
import { userRoutes } from "@/app/backoffice/users/_lib/userRoutes";
import { UserStatusBadge } from "@/app/backoffice/users/_components/UserStatusBadge";
import { RolesBadges } from "@/app/backoffice/users/_components/RolesBadges";

// The email is the row's link to the member's user detail: a real anchor, so it is reachable by keyboard and
// announced as a link, and the address it names is in its own text. It carries no `title`: the truncated text
// brings its own full-value tooltip.
const renderEmailCell = (row: OrganizationMember) => (
  <Link
    href={safeHref(userRoutes.detail(row.userId))}
    className="text-foreground block min-w-0 underline-offset-2 hover:underline"
    data-testid={`organization-members__link-${row.userId}`}
  >
    <TruncatedText value={row.email} className="min-w-0" />
  </Link>
);

const renderRolesCell = (row: OrganizationMember) => (
  <RolesBadges roles={row.roles} testId={`organization-members__roles-${row.userId}`} />
);

const renderStatusCell = (row: OrganizationMember) => (
  <UserStatusBadge status={row.status} testId={`organization-members__status-${row.userId}`} />
);

function JoinedCell({ row }: Readonly<{ row: OrganizationMember }>) {
  const dates = useDateTimeProvider();
  return (
    <span
      className="tabular-nums"
      title={dates.formatIsoToLocalDateTime(row.joinedAt)}
      data-testid={`organization-members__joined-${row.userId}`}
    >
      {dates.formatIsoToRelative(row.joinedAt)}
    </span>
  );
}

const renderJoinedCell = (row: OrganizationMember) => <JoinedCell row={row} />;

export function OrganizationMembersTable({ members }: Readonly<{ members: OrganizationMember[] }>) {
  const t = useTranslations("organization");
  const columns: DataTableColumn<OrganizationMember>[] = [
    { id: "email", header: t("members.email"), cell: renderEmailCell, className: "min-w-0" },
    {
      id: "roles",
      header: t("members.roles"),
      cell: renderRolesCell,
      className: "whitespace-nowrap",
      colClassName: "w-48",
    },
    {
      id: "status",
      header: t("members.status"),
      cell: renderStatusCell,
      className: "whitespace-nowrap",
      colClassName: "w-28",
    },
    {
      id: "joinedAt",
      header: t("members.joined"),
      cell: renderJoinedCell,
      className: "whitespace-nowrap",
      colClassName: "w-32",
    },
  ];

  return (
    <div
      className="organization-members relative overflow-x-auto"
      data-testid="organization-members"
    >
      <DataTable
        columns={columns}
        data={members}
        rowKey={(row) => row.userId}
        caption={t("members.caption")}
        rowTestId={(row) => `organization-members__row-${row.userId}`}
        testId="organization-members__table"
        emptyState={
          <p
            className="text-muted-foreground border-border rounded-lg border border-dashed p-6 text-center text-sm"
            data-testid="organization-members__empty-page"
          >
            {t("members.emptyPage")}
          </p>
        }
        layout="fixed"
        className="organization-members__table min-w-[36rem]"
      />
    </div>
  );
}
