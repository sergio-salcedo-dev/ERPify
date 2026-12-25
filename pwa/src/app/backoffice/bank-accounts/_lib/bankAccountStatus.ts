import type { StatusBadgeVariant } from "@/components/erpify";
import type { BankAccountStatus } from "@/context/backoffice/bankaccount/domain/BankAccount";

/**
 * Badge colour of the account lifecycle status, keyed by the wire identity value
 * (`ACTIVE`/`INACTIVE`/`CLOSED`) the API emits — never a label. Shared by every
 * account list/detail surface; its text comes from `useBankAccountStatusLabels`.
 */
export const BANK_ACCOUNT_STATUS_VARIANT: Record<BankAccountStatus, StatusBadgeVariant> = {
  ACTIVE: "success",
  INACTIVE: "warning",
  CLOSED: "neutral",
};
