"use client";

import { useState, type ComponentProps } from "react";
import { useLocale, useTranslations } from "next-intl";
import type { BankAccountEvidence } from "@/context/backoffice/bankaccount/domain/BankAccountEvidence";
import { CurrentPasswordDialog } from "@/app/backoffice/_components/CurrentPasswordDialog";
import { SLOT, SlottedMessage } from "@/components/erpify";
import type { PasswordProof } from "@/context/shared/access/domain/PasswordProof";

type PasswordDialogProps = ComponentProps<typeof CurrentPasswordDialog>;

/**
 * Confirms erasing a document filed by mistake, the one correction a misfiled piece of evidence has:
 * its link never changes account, so the document is erased and the right original filed again on
 * the correct account. It says plainly that the erasure is permanent, and the shared password step
 * makes a borrowed session unable to perform it: a wrong password stays on its field, every other
 * outcome closes the dialog and the owner reports it.
 *
 * The copy is drawn from the last evidence shown, so the card keeps its text through the close
 * animation after the owner clears `target`; the typed password still dies with the dialog.
 */
export function EraseEvidenceDialog({
  target,
  onClose,
  onClosed,
  finalFocus,
  onConfirm,
}: Readonly<{
  /** The evidence whose document is erased; `null` closes the dialog. */
  target: BankAccountEvidence | null;
  onClose: () => void;
  /** Runs once the dialog has finished closing. */
  onClosed?: () => void;
  finalFocus?: PasswordDialogProps["finalFocus"];
  /**
   * Erases `target`'s document. Resolving closes the dialog; rejecting with a refused-proof
   * `HttpError` keeps it open with the message on the field.
   */
  onConfirm: (target: BankAccountEvidence, proof: PasswordProof) => Promise<void>;
}>) {
  const t = useTranslations("bankAccounts");
  const locale = useLocale();
  const [shown, setShown] = useState<BankAccountEvidence | null>(target);
  if (target !== null && target !== shown) setShown(target);
  const name = shown?.documentName ?? t("evidence.unnamed");

  return (
    <CurrentPasswordDialog
      open={target !== null}
      onOpenChange={(open) => {
        if (!open) onClose();
      }}
      onOpenChangeComplete={(open) => {
        if (!open) onClosed?.();
      }}
      finalFocus={finalFocus}
      title={t("erase.title")}
      description={
        <SlottedMessage message={t("erase.description", { name: SLOT })}>
          <span className="text-foreground font-semibold break-words">{name}</span>
        </SlottedMessage>
      }
      confirmLabel={t("erase.confirm")}
      tone="destructive"
      helper={t("erase.helper")}
      ownerLang={locale}
      testIdPrefix="bank-accounts-detail__evidence-erase"
      testIdSeparator="-"
      onConfirm={async (proof) => {
        if (shown !== null) await onConfirm(shown, proof);
      }}
    />
  );
}
