"use client";

import { useMemo } from "react";
import { useTranslations } from "next-intl";
import Link from "next/link";
import { useRouter } from "next/navigation";
import type { Bank } from "@/context/backoffice/bank/domain/Bank";
import type { ProblemDetails } from "@/context/shared/error/domain/ProblemDetails";
import { DataTable, ImageDisplay, StatusBadge, TruncatedText } from "@/components/erpify";
import type { DataTableColumn, DataTableSelection, DataTableSort } from "@/components/erpify";
import { useDateTimeProvider } from "@/context/shared/date-time-provider/infrastructure/useDateTimeProvider";
import { useNumberFormatter } from "@/context/shared/number-formatter/infrastructure/useNumberFormatter";
import { safeHref } from "@/context/shared/navigation/domain/safeHref";
import { isRecentlyCreated } from "../_lib/bankRecency";
import { bankRoutes } from "../_lib/bankRoutes";
import type { BankColumnKey } from "../_lib/bankColumns";
import { useBankColumnLabels } from "../_lib/useBankColumnLabels";
import { BankRowActions } from "./BankRowActions";

interface BanksTableProps {
  banks: Bank[];
  /** Which columns are visible (shortName + name always rendered; the rest are toggleable). */
  visible: BankColumnKey[];
  sort?: DataTableSort | null;
  onSortChange?: (sort: DataTableSort | null) => void;
  onBankDeleted?: (id: string) => void;
  onBankDeleteFailed: (id: string, problem: ProblemDetails) => void;
  selection?: DataTableSelection;
  onBankPeek?: (id: string) => void;
  density?: "compact" | "comfortable";
}

const renderCodeCell = (row: Bank) => (
  <TruncatedText
    value={row.shortName}
    className="font-mono text-xs font-medium uppercase"
    openOnRowFocus={false}
  />
);

// The logo is decorative here (alt=""): the name sits beside it, so the image adds no second accessible
// name. Its id is `row.id`-keyed like every other per-row address.
const renderNameCell = (row: Bank) => (
  <div className="flex min-w-0 items-center gap-2">
    <ImageDisplay
      imageId={row.logoImageId}
      alt=""
      className="size-7 rounded-md"
      testId={`banks-table__logo-${row.id}`}
    />
    <TruncatedText value={row.name} className="min-w-0 flex-1" />
  </div>
);

// Banks carry no domain status field; the list-level status is recency: a
// recently-created bank reads "New", everything else "Active". The badge
// lives in this dedicated column — never inline with the name.
function RecencyCell({ row }: Readonly<{ row: Bank }>) {
  const t = useTranslations("banks");
  const dates = useDateTimeProvider();
  return isRecentlyCreated(row.createdAt, dates) ? (
    <StatusBadge variant="success" label={t("status.new")} testId={`banks-table__new-${row.id}`} />
  ) : (
    <StatusBadge variant="neutral" label={t("status.active")} />
  );
}

const renderStatusCell = (row: Bank) => <RecencyCell row={row} />;

function RelativeCell({ iso, testId }: Readonly<{ iso: string; testId: string }>) {
  const dates = useDateTimeProvider();
  return (
    <span className="tabular-nums" title={dates.formatIsoToLocalDateTime(iso)} data-testid={testId}>
      {dates.formatIsoToRelative(iso)}
    </span>
  );
}

const renderCreatedAtCell = (row: Bank) => (
  <RelativeCell iso={row.createdAt} testId={`banks-table__created-${row.id}`} />
);
const renderUpdatedAtCell = (row: Bank) => (
  <RelativeCell iso={row.updatedAt} testId={`banks-table__updated-${row.id}`} />
);

function AccountsCell({ row }: Readonly<{ row: Bank }>) {
  const count = useNumberFormatter().formatNumber(row.accountCount);
  const testId = `banks-table__accounts-${row.id}`;
  return row.accountCount > 0 ? (
    <Link
      href={safeHref(bankRoutes.accounts(row.id))}
      className="text-[var(--erpify-brand)] tabular-nums text-xs hover:underline"
      data-testid={testId}
    >
      {count}
    </Link>
  ) : (
    <span className="text-muted-foreground tabular-nums text-xs" data-testid={testId}>
      {count}
    </span>
  );
}

const renderAccountsCell = (row: Bank) => <AccountsCell row={row} />;

function buildBanksColumns(
  visible: BankColumnKey[],
  headers: Readonly<Record<BankColumnKey | "actions", string>>,
  onBankDeleteFailed: (id: string, problem: ProblemDetails) => void,
  onBankDeleted?: (id: string) => void,
): DataTableColumn<Bank>[] {
  const shown = new Set(visible);
  const renderActionsCell = (row: Bank) => (
    <BankRowActions
      id={row.id}
      name={row.name}
      surface="table"
      accountCount={row.accountCount}
      reveal="row"
      onBankDeleted={onBankDeleted}
      onBankDeleteFailed={onBankDeleteFailed}
      className="justify-end"
    />
  );

  const columns: DataTableColumn<Bank>[] = [
    {
      id: "shortName",
      header: headers.shortName,
      sortable: true,
      cell: renderCodeCell,
      className: "min-w-0",
      colClassName: "w-28",
    },
    {
      id: "name",
      header: headers.name,
      sortable: true,
      cell: renderNameCell,
      className: "min-w-0",
    },
  ];
  if (shown.has("status")) {
    columns.push({
      id: "status",
      header: headers.status,
      cell: renderStatusCell,
      className: "whitespace-nowrap",
      colClassName: "w-24",
    });
  }
  if (shown.has("accounts")) {
    columns.push({
      id: "accounts",
      header: headers.accounts,
      align: "right",
      cell: renderAccountsCell,
      className: "banks-table__col--accounts hidden lg:table-cell",
      colClassName: "w-[72px] max-lg:hidden",
    });
  }
  if (shown.has("updatedAt")) {
    columns.push({
      id: "updatedAt",
      header: headers.updatedAt,
      sortable: true,
      cell: renderUpdatedAtCell,
      className: "banks-table__col--lg hidden lg:table-cell",
      colClassName: "w-32 max-lg:hidden",
    });
  }
  if (shown.has("createdAt")) {
    columns.push({
      id: "createdAt",
      header: headers.createdAt,
      sortable: true,
      cell: renderCreatedAtCell,
      className: "banks-table__col--xl hidden xl:table-cell",
      colClassName: "w-32 max-xl:hidden",
    });
  }
  columns.push({
    id: "actions",
    header: headers.actions,
    align: "right",
    className: "banks-table__col--actions",
    colClassName: "w-28",
    cell: renderActionsCell,
  });
  return columns;
}

export function BanksTable({
  banks,
  visible,
  sort,
  onSortChange,
  onBankDeleted,
  onBankDeleteFailed,
  selection,
  onBankPeek,
  density = "compact",
}: Readonly<BanksTableProps>) {
  const t = useTranslations("banks");
  const labels = useBankColumnLabels();
  const router = useRouter();

  const columns = useMemo(
    () =>
      buildBanksColumns(
        visible,
        { ...labels, actions: t("fields.actions") },
        onBankDeleteFailed,
        onBankDeleted,
      ),
    [visible, labels, t, onBankDeleteFailed, onBankDeleted],
  );

  return (
    <div
      className="banks-table relative overflow-x-auto sm:mx-0 lg:overflow-x-visible"
      data-testid="banks-table"
    >
      <DataTable
        columns={columns}
        data={banks}
        rowKey={(row) => row.id}
        caption={t("list.caption")}
        density={density}
        sort={sort ?? undefined}
        onSortChange={onSortChange}
        selection={selection}
        onRowActivate={(row) => router.push(safeHref(bankRoutes.detail(row.id)))}
        onRowPeek={onBankPeek}
        rowTestId={(row) => `banks-table__row-${row.id}`}
        testId="banks-table__inner"
        layout="fixed"
        className="banks-table__inner min-w-[44rem]"
      />
    </div>
  );
}
