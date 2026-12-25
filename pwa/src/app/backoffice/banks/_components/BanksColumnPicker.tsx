"use client";

import { ResourceColumnPicker } from "@/components/erpify";
import { TOGGLEABLE_COLUMNS, PINNED_COLUMNS, type BankColumnKey } from "../_lib/bankColumns";
import { useBankColumnLabels } from "../_lib/useBankColumnLabels";

/** Banks list column visibility picker — wires the shared picker to the bank column catalog. */
export function BanksColumnPicker({
  visible,
  onChange,
  testId,
}: Readonly<{
  visible: BankColumnKey[];
  onChange: (n: BankColumnKey[]) => void;
  testId?: string;
}>) {
  const labels = useBankColumnLabels();
  return (
    <ResourceColumnPicker
      visible={visible}
      onChange={onChange}
      labels={labels}
      pinned={PINNED_COLUMNS}
      toggleable={TOGGLEABLE_COLUMNS}
      itemTestIdPrefix="banks-columns"
      testId={testId}
    />
  );
}
