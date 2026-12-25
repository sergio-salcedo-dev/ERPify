"use client";

import { useCallback, useState } from "react";
import { useTranslations } from "next-intl";
import {
  DataTable,
  StatusBadge,
  TruncatedText,
  type DataTableColumn,
  type ListDensity,
} from "@/components/erpify";
import type { ProblemDetails } from "@/context/shared/error/domain/ProblemDetails";
import type {
  BankAccount,
  BankAccountStatus,
} from "@/context/backoffice/bankaccount/domain/BankAccount";
import type { BankAccountColumnKey } from "../../../../bank-accounts/_lib/bankAccountColumns";
import { BANK_ACCOUNT_STATUS_VARIANT } from "../../../../bank-accounts/_lib/bankAccountStatus";
import { useBankAccountColumnLabels } from "../../../../bank-accounts/_lib/useBankAccountColumnLabels";
import { useBankAccountStatusLabels } from "../../../../bank-accounts/_lib/useBankAccountStatusLabels";
import { IbanCell } from "./IbanCell";
import { BankAccountRowActions } from "./BankAccountRowActions";
import { bankAccountRoutes } from "../_lib/bankAccountRoutes";

/**
 * Optional row-mutation hooks. When `bankId` + the delete callbacks are
 * supplied, the table renders an Actions column (edit / delete) per row; when
 * omitted the table stays read-only (the original list contract).
 */
interface BankAccountRowMutations {
  bankId: string;
  onAccountDeleted: (id: string) => void;
  onAccountDeleteFailed: (id: string, problem: ProblemDetails) => void;
}

interface BankAccountsTableProps {
  accounts: BankAccount[];
  density?: ListDensity;
  mutations?: BankAccountRowMutations;
}

interface ColumnContext {
  labels: Readonly<Record<BankAccountColumnKey, string>>;
  statusLabels: Readonly<Record<BankAccountStatus, string>>;
  actionsLabel: string;
  revealedId: string | null;
  onReveal: (id: string) => void;
  onHide: () => void;
  mutations?: BankAccountRowMutations;
}

// Built outside the component so the cell renderers are not re-declared as
// nested components on every render — the table's reveal state flows in as
// `ColumnContext`.
function buildColumns({
  labels,
  statusLabels,
  actionsLabel,
  revealedId,
  onReveal,
  onHide,
  mutations,
}: ColumnContext): DataTableColumn<BankAccount>[] {
  const columns: DataTableColumn<BankAccount>[] = [
    {
      id: "holder",
      header: labels.holderName,
      colClassName: mutations ? "w-[20%]" : "w-[26%]",
      cell: (account) => <TruncatedText value={account.holderName} openOnRowFocus />,
    },
    {
      id: "iban",
      header: labels.iban,
      colClassName: mutations ? "w-[30%]" : "w-[34%]",
      cell: (account) => (
        <IbanCell
          iban={account.iban}
          revealed={revealedId === account.id}
          onReveal={() => onReveal(account.id)}
          onHide={onHide}
          testId={`bank-accounts-table__iban-${account.id}`}
        />
      ),
    },
    {
      id: "alias",
      header: labels.alias,
      colClassName: mutations ? "w-[14%]" : "w-[18%]",
      cell: (account) =>
        account.alias ? (
          <TruncatedText value={account.alias} openOnRowFocus={false} />
        ) : (
          <span className="text-muted-foreground">—</span>
        ),
    },
    {
      id: "currency",
      header: labels.currency,
      colClassName: mutations ? "w-[9%]" : "w-[10%]",
      cell: (account) => <span className="font-mono">{account.currency}</span>,
    },
    {
      id: "status",
      header: labels.status,
      colClassName: mutations ? "w-[13%]" : "w-[12%]",
      cell: (account) => (
        <StatusBadge
          variant={BANK_ACCOUNT_STATUS_VARIANT[account.status]}
          label={statusLabels[account.status]}
        />
      ),
    },
  ];

  if (mutations) {
    columns.push({
      id: "actions",
      header: actionsLabel,
      colClassName: "w-[14%]",
      cell: (account) => (
        <BankAccountRowActions
          id={account.id}
          editHref={bankAccountRoutes.edit(mutations.bankId, account.id)}
          holderName={account.holderName}
          status={account.status}
          onAccountDeleted={mutations.onAccountDeleted}
          onAccountDeleteFailed={mutations.onAccountDeleteFailed}
        />
      ),
    });
  }

  return columns;
}

/**
 * Read-only table of a bank's associated accounts: Holder, IBAN (masked with a
 * per-row reveal), Alias, Currency, Status. Rows do not navigate (v1). The IBAN
 * reveal is single-flight — the table holds one `revealedId`, so revealing one
 * row re-masks the rest — and it resets whenever the page (the `accounts` array)
 * changes, so paginating always re-masks (PII).
 */
export function BankAccountsTable({
  accounts,
  density,
  mutations,
}: Readonly<BankAccountsTableProps>) {
  const t = useTranslations("bankAccounts");
  const labels = useBankAccountColumnLabels();
  const statusLabels = useBankAccountStatusLabels();
  const [revealedId, setRevealedId] = useState<string | null>(null);

  // A new page (or a reconcile) replaces the array — re-mask any revealed IBAN.
  // Adjusted during render (not an effect) so the re-mask is applied before the
  // new rows ever paint a stale revealed state.
  const [prevAccounts, setPrevAccounts] = useState(accounts);
  if (accounts !== prevAccounts) {
    setPrevAccounts(accounts);
    setRevealedId(null);
  }

  // Stable identity: IbanCell keys its ~10s auto-hide timer on `onHide`, so a
  // fresh closure each render would restart the countdown on every ancestor
  // re-render and keep the IBAN visible past the intended window.
  const hideRevealed = useCallback(() => setRevealedId(null), []);

  const columns = buildColumns({
    labels,
    statusLabels,
    actionsLabel: t("fields.actions"),
    revealedId,
    onReveal: setRevealedId,
    onHide: hideRevealed,
    mutations,
  });

  return (
    <div className="bank-accounts-table relative overflow-x-auto">
      <DataTable
        columns={columns}
        data={accounts}
        rowKey={(account) => account.id}
        rowTestId={(account) => `bank-accounts-table__row-${account.id}`}
        caption={t("ofBank.caption")}
        density={density}
        layout="fixed"
        className="min-w-[52rem]"
        testId="bank-accounts-table"
      />
    </div>
  );
}
