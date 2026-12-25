"use client";

import { useRouter } from "next/navigation";
import { useTranslations } from "next-intl";
import type { User } from "@/context/backoffice/user/domain/User";
import { DataTable, TruncatedText } from "@/components/erpify";
import type { DataTableColumn, DataTableSelection, DataTableSort } from "@/components/erpify";
import type { ProblemDetails } from "@/context/shared/error/domain/ProblemDetails";
import { useDateTimeProvider } from "@/context/shared/date-time-provider/infrastructure/useDateTimeProvider";
import { safeHref } from "@/context/shared/navigation/domain/safeHref";
import { UserAvatar } from "@/app/backoffice/_components/UserAvatar";
import { userRoutes } from "../_lib/userRoutes";
import type { UserColumnKey } from "../_lib/userColumns";
import { useUserColumnLabels } from "../_lib/useUserLabels";
import { UserStatusBadge } from "./UserStatusBadge";
import { RolesBadges } from "./RolesBadges";
import { UserRowActions } from "./UserRowActions";

interface UsersTableProps {
  users: User[];
  /** Which columns are visible (email always rendered; the rest are toggleable). */
  visible: UserColumnKey[];
  sort?: DataTableSort | null;
  onSortChange?: (sort: DataTableSort | null) => void;
  selection?: DataTableSelection;
  onUserPeek?: (id: string) => void;
  density?: "compact" | "comfortable";
  onInvitationChanged: () => void;
  onInvitationActionFailed: (problem: ProblemDetails) => void;
}

// The avatar is decorative (alt=""): the email sits beside it, so it adds no second accessible name.
// Its id is `row.id`-keyed like every other per-row address.
const renderEmailCell = (row: User) => (
  <div className="flex min-w-0 items-center gap-2">
    <UserAvatar user={row} className="size-7 rounded-md" testId={`users-table__avatar-${row.id}`} />
    <TruncatedText value={row.email} className="min-w-0 flex-1" />
  </div>
);

const renderRolesCell = (row: User) => (
  <RolesBadges roles={row.roles} testId={`users-table__roles-${row.id}`} />
);

const renderStatusCell = (row: User) => (
  <UserStatusBadge status={row.status} testId={`users-table__status-${row.id}`} />
);

function RelativeCell({ iso, testId }: Readonly<{ iso: string; testId: string }>) {
  const dates = useDateTimeProvider();
  return (
    <span className="tabular-nums" title={dates.formatIsoToLocalDateTime(iso)} data-testid={testId}>
      {dates.formatIsoToRelative(iso)}
    </span>
  );
}

const renderCreatedAtCell = (row: User) => (
  <RelativeCell iso={row.createdAt} testId={`users-table__created-${row.id}`} />
);
const renderUpdatedAtCell = (row: User) => (
  <RelativeCell iso={row.updatedAt} testId={`users-table__updated-${row.id}`} />
);

function buildUsersColumns(
  headers: Readonly<Record<UserColumnKey | "actions", string>>,
  visible: UserColumnKey[],
  onInvitationChanged: () => void,
  onInvitationActionFailed: (problem: ProblemDetails) => void,
): DataTableColumn<User>[] {
  const shown = new Set(visible);
  const renderActionsCell = (row: User) => (
    <UserRowActions
      id={row.id}
      email={row.email}
      status={row.status}
      surface="table"
      reveal="row"
      onInvitationChanged={onInvitationChanged}
      onInvitationActionFailed={onInvitationActionFailed}
      className="justify-end"
    />
  );

  const columns: DataTableColumn<User>[] = [
    {
      id: "email",
      header: headers.email,
      sortable: true,
      cell: renderEmailCell,
      className: "min-w-0",
    },
  ];
  if (shown.has("roles")) {
    columns.push({
      id: "roles",
      header: headers.roles,
      cell: renderRolesCell,
      className: "whitespace-nowrap",
      colClassName: "w-48",
    });
  }
  if (shown.has("status")) {
    columns.push({
      id: "status",
      header: headers.status,
      sortable: true,
      cell: renderStatusCell,
      className: "whitespace-nowrap",
      colClassName: "w-28",
    });
  }
  if (shown.has("createdAt")) {
    columns.push({
      id: "createdAt",
      header: headers.createdAt,
      sortable: true,
      cell: renderCreatedAtCell,
      className: "users-table__col--lg hidden lg:table-cell",
      colClassName: "w-32 max-lg:hidden",
    });
  }
  if (shown.has("updatedAt")) {
    columns.push({
      id: "updatedAt",
      header: headers.updatedAt,
      sortable: true,
      cell: renderUpdatedAtCell,
      className: "users-table__col--xl hidden xl:table-cell",
      colClassName: "w-32 max-xl:hidden",
    });
  }
  columns.push({
    id: "actions",
    header: headers.actions,
    align: "right",
    className: "users-table__col--actions",
    colClassName: "w-28",
    cell: renderActionsCell,
  });
  return columns;
}

export function UsersTable({
  users,
  visible,
  sort,
  onSortChange,
  selection,
  onUserPeek,
  density = "compact",
  onInvitationChanged,
  onInvitationActionFailed,
}: Readonly<UsersTableProps>) {
  const t = useTranslations("users");
  const columnLabels = useUserColumnLabels();
  const router = useRouter();

  // Built per render, deliberately unmemoized. The row actions are callbacks the owner recreates every render,
  // so any dependency array containing them never matches twice — and the compiler-backed hook lint rejects
  // the `useCallback` spelling that would stabilise them, because the dependencies it infers are not the ones
  // that keep the closure fresh. What is left is six column descriptors, which `<DataTable>` only iterates.
  const columns = buildUsersColumns(
    { ...columnLabels, actions: t("field.actions") },
    visible,
    onInvitationChanged,
    onInvitationActionFailed,
  );

  return (
    <div
      className="users-table relative overflow-x-auto sm:mx-0 lg:overflow-x-visible"
      data-testid="users-table"
    >
      <DataTable
        columns={columns}
        data={users}
        rowKey={(row) => row.id}
        caption={t("list.caption")}
        density={density}
        sort={sort ?? undefined}
        onSortChange={onSortChange}
        selection={selection}
        onRowActivate={(row) => router.push(safeHref(userRoutes.detail(row.id)))}
        onRowPeek={onUserPeek}
        rowTestId={(row) => `users-table__row-${row.id}`}
        testId="users-table__inner"
        layout="fixed"
        className="users-table__inner min-w-[44rem]"
      />
    </div>
  );
}
