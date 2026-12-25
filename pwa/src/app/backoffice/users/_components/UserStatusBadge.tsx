"use client";

import { StatusBadge, type StatusBadgeVariant } from "@/components/erpify";
import { UserStatus } from "@/context/shared/access/domain/UserStatus";
import { useUserLabels } from "../_lib/useUserLabels";

// Tones are semantic, never color-only (the label always rides along): ACTIVE is
// the only "good" state (success); SUSPENDED is a recoverable hold (warning);
// DEACTIVATED and REVOKED are inert "off" states (neutral, not an app error) that
// the label — not the tone — tells apart; INVITED is informational — pending a
// first sign-in.
const VARIANT: Record<UserStatus, StatusBadgeVariant> = {
  [UserStatus.INVITED]: "info",
  [UserStatus.ACTIVE]: "success",
  [UserStatus.SUSPENDED]: "warning",
  [UserStatus.DEACTIVATED]: "neutral",
  [UserStatus.REVOKED]: "neutral",
};

export function UserStatusBadge({
  status,
  testId,
}: Readonly<{ status: UserStatus; testId?: string }>) {
  const labels = useUserLabels();
  // The status arrives from the API as a string the type only promises: a state this build does not know is
  // shown as its raw token, neutral, rather than as an empty badge.
  const variant = (VARIANT as Record<string, StatusBadgeVariant | undefined>)[status] ?? "neutral";
  const { text, lang } = labels.status(status);
  return <StatusBadge variant={variant} label={text} lang={lang} testId={testId} />;
}
