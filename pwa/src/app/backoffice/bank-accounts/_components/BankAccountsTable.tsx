"use client";

import { useMemo } from "react";
import { useTranslations } from "next-intl";
import { useRouter } from "next/navigation";
import {
  DataTable,
  StatusBadge,
  TruncatedText,
  type DataTableColumn,
  type DataTableSelection,
  type DataTableSort,
  type ListDensity,
} from "@/components/erpify";
import type { ProblemDetails } from "@/context/shared/error/domain/ProblemDetails";
import type { BankAccountStatus } from "@/context/backoffice/bankaccount/domain/BankAccount";
import type { BankAccountCollectionRow } from "@/context/backoffice/bankaccount/domain/BankAccountCollectionRow";
import { safeHref } from "@/context/shared/navigation/domain/safeHref";
import { IbanCell } from "../../banks/[id]/accounts/_components/IbanCell";
import { BankAccountRowActions } from "../../banks/[id]/accounts/_components/BankAccountRowActions";
import { bankAccountRoutes } from "../_lib/bankAccountRoutes";
import type { BankAccountColumnKey } from "../_lib/bankAccountColumns";
import { BANK_ACCOUNT_STATUS_VARIANT } from "../_lib/bankAccountStatus";
import { useBankAccountColumnLabels } from "../_lib/useBankAccountColumnLabels";
import { useBankAccountStatusLabels } from "../_lib/useBankAccountStatusLabels";
import { useIbanReveal } from "./useIbanReveal";

interface BankAccountsTableProps {
  accounts: BankAccountCollectionRow[];
  /** Which columns are visible (bank + holder + iban always rendered; rest toggle). */
  visible: BankAccountColumnKey[];
  sort?: DataTableSort | null;
  onSortChange?: (sort: DataTableSort | null) => void;
  onAccountDeleted?: (id: string) => void;
  onAccountDeleteFailed: (id: string, problem: ProblemDetails) => void;
  selection?: DataTableSelection;
  density?: ListDensity;
}

interface ColumnContext {
  labels: Readonly<Record<BankAccountColumnKey, string>>;
  statusLabels: Readonly<Record<BankAccountStatus, string>>;
  actionsLabel: string;
  visible: Set<BankAccountColumnKey>;
  revealedId: string | null;
  onReveal: (id: string) => void;
  onHide: () => void;
  onAccountDeleted?: (id: string) => void;
  onAccountDeleteFailed: (id: string, problem: ProblemDetails) => void;
}

const emptyCell = <span className="text-muted-foreground">—</span>;

// Built outside the component so the cell renderers are not re-declared on every
// render — the table's reveal state flows in as `ColumnContext`.
function buildColumns({
  labels,
  statusLabels,
  actionsLabel,
  visible,
  revealedId,
  onReveal,
  onHide,
  onAccountDeleted,
  onAccountDeleteFailed,
}: ColumnContext): DataTableColumn<BankAccountCollectionRow>[] {
  const columns: DataTableColumn<BankAccountCollectionRow>[] = [
    {
      id: "bank",
      header: labels.bank,
      colClassName: "w-[20%]",
      className: "min-w-0",
      cell: (account) => (
        <div className="bank-accounts-list__bank min-w-0">
          <TruncatedText
            value={account.bankName}
            className="text-foreground text-sm font-medium"
            openOnRowFocus={false}
            testId={`bank-accounts-list__bank-${account.id}`}
          />
          <span className="text-muted-foreground block truncate font-mono text-xs uppercase">
            {account.bankShortName}
          </span>
        </div>
      ),
    },
    {
      id: "holderName",
      header: labels.holderName,
      sortable: true,
      colClassName: "w-[20%]",
      className: "min-w-0",
      cell: (account) => <TruncatedText value={account.holderName} openOnRowFocus />,
    },
    {
      id: "iban",
      header: labels.iban,
      colClassName: "w-[24%]",
      cell: (account) => (
        <IbanCell
          iban={account.iban}
          revealed={revealedId === account.id}
          onReveal={() => onReveal(account.id)}
          onHide={onHide}
          testId={`bank-accounts-list__iban-${account.id}`}
        />
      ),
    },
  ];

  if (visible.has("alias")) {
    columns.push({
      id: "alias",
      header: labels.alias,
      colClassName: "w-[12%] max-lg:hidden",
      className: "banks-accounts-list__col--alias hidden lg:table-cell min-w-0",
      cell: (account) =>
        account.alias ? <TruncatedText value={account.alias} openOnRowFocus={false} /> : emptyCell,
    });
  }
  if (visible.has("bic")) {
    columns.push({
      id: "bic",
      header: labels.bic,
      colClassName: "w-[12%] max-xl:hidden",
      className: "bank-accounts-list__col--bic hidden xl:table-cell",
      cell: (account) =>
        account.bic ? (
          <span className="font-mono text-xs uppercase">{account.bic}</span>
        ) : (
          emptyCell
        ),
    });
  }
  if (visible.has("currency")) {
    columns.push({
      id: "currency",
      header: labels.currency,
      colClassName: "w-[10%] max-xl:hidden",
      className: "bank-accounts-list__col--currency hidden xl:table-cell",
      cell: (account) => <span className="font-mono">{account.currency}</span>,
    });
  }
  if (visible.has("status")) {
    columns.push({
      id: "status",
      header: labels.status,
      colClassName: "w-24",
      className: "whitespace-nowrap",
      cell: (account) => (
        <StatusBadge
          variant={BANK_ACCOUNT_STATUS_VARIANT[account.status]}
          label={statusLabels[account.status]}
        />
      ),
    });
  }

  columns.push({
    id: "actions",
    header: actionsLabel,
    align: "right",
    colClassName: "w-28",
    className: "bank-accounts-list__col--actions",
    cell: (account) => (
      <BankAccountRowActions
        id={account.id}
        editHref={bankAccountRoutes.edit(account.id)}
        holderName={account.holderName}
        status={account.status}
        onAccountDeleted={onAccountDeleted}
        onAccountDeleteFailed={onAccountDeleteFailed}
        className="justify-end"
      />
    ),
  });

  return columns;
}

/**
 * Cross-bank accounts table: owning Bank, Holder, IBAN (masked, single-flight
 * reveal), plus toggleable Alias/BIC/Currency/Status and per-row actions. Rows
 * activate to the standalone detail page; the reveal resets whenever the page
 * (the `accounts` array) changes so paginating always re-masks (PII).
 */
export function BankAccountsTable({
  accounts,
  visible,
  sort,
  onSortChange,
  onAccountDeleted,
  onAccountDeleteFailed,
  selection,
  density = "compact",
}: Readonly<BankAccountsTableProps>) {
  const t = useTranslations("bankAccounts");
  const router = useRouter();
  const labels = useBankAccountColumnLabels();
  const statusLabels = useBankAccountStatusLabels();
  const { revealedId, reveal, hide } = useIbanReveal(accounts);

  const columns = useMemo(
    () =>
      buildColumns({
        labels,
        statusLabels,
        actionsLabel: t("fields.actions"),
        visible: new Set(visible),
        revealedId,
        onReveal: reveal,
        onHide: hide,
        onAccountDeleted,
        onAccountDeleteFailed,
      }),
    [
      labels,
      statusLabels,
      t,
      visible,
      revealedId,
      reveal,
      hide,
      onAccountDeleted,
      onAccountDeleteFailed,
    ],
  );

  return (
    <div
      className="bank-accounts-list__table relative overflow-x-auto sm:mx-0 lg:overflow-x-visible"
      data-testid="bank-accounts-list__table"
    >
      <DataTable
        columns={columns}
        data={accounts}
        rowKey={(account) => account.id}
        caption={t("list.caption")}
        density={density}
        sort={sort ?? undefined}
        onSortChange={onSortChange}
        selection={selection}
        onRowActivate={(account) => router.push(safeHref(bankAccountRoutes.detail(account.id)))}
        rowTestId={(account) => `bank-accounts-list__row-${account.id}`}
        testId="bank-accounts-list__table-inner"
        layout="fixed"
        className="bank-accounts-list__table-inner min-w-[52rem]"
      />
    </div>
  );
}
