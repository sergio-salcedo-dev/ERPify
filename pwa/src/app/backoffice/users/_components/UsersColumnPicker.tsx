"use client";

import { ResourceColumnPicker } from "@/components/erpify";
import { TOGGLEABLE_COLUMNS, PINNED_COLUMNS, type UserColumnKey } from "../_lib/userColumns";
import { useUserColumnLabels } from "../_lib/useUserLabels";

/** Users list column visibility picker — wires the shared picker to the user column catalog. */
export function UsersColumnPicker({
  visible,
  onChange,
  testId,
}: Readonly<{
  visible: UserColumnKey[];
  onChange: (n: UserColumnKey[]) => void;
  testId?: string;
}>) {
  const labels = useUserColumnLabels();
  return (
    <ResourceColumnPicker
      visible={visible}
      onChange={onChange}
      labels={labels}
      pinned={PINNED_COLUMNS}
      toggleable={TOGGLEABLE_COLUMNS}
      itemTestIdPrefix="users-columns"
      testId={testId}
    />
  );
}
