"use client";

import { ResourceColumnPicker } from "@/components/erpify";
import {
  TOGGLEABLE_COLUMNS,
  PINNED_COLUMNS,
  type BankAccountColumnKey,
} from "../_lib/bankAccountColumns";
import { useBankAccountColumnLabels } from "../_lib/useBankAccountColumnLabels";

/** Accounts list column visibility picker — wires the shared picker to the account column catalog. */
export function BankAccountsColumnPicker({
  visible,
  onChange,
  testId,
}: Readonly<{
  visible: BankAccountColumnKey[];
  onChange: (n: BankAccountColumnKey[]) => void;
  testId?: string;
}>) {
  const labels = useBankAccountColumnLabels();
  return (
    <ResourceColumnPicker
      visible={visible}
      onChange={onChange}
      labels={labels}
      pinned={PINNED_COLUMNS}
      toggleable={TOGGLEABLE_COLUMNS}
      itemTestIdPrefix="bank-accounts-columns"
      testId={testId}
    />
  );
}
