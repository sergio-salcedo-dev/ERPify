"use client";

import { useState, type ComponentProps } from "react";
import type { BankAccountEvidence } from "@/context/backoffice/bankaccount/domain/BankAccountEvidence";
import { CurrentPasswordDialog } from "@/app/backoffice/_components/CurrentPasswordDialog";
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
  const [shown, setShown] = useState<BankAccountEvidence | null>(target);
  if (target !== null && target !== shown) setShown(target);
  const name = shown?.documentName ?? "Unnamed document";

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
      title="Erase this document"
      description={
        <>
          <span className="text-foreground font-semibold break-words">{name}</span> will be erased
          for good and cannot be recovered, not even from a backup. Do this only for a document
          filed by mistake; you can then file the right original on the correct account.
        </>
      }
      confirmLabel="Erase permanently"
      tone="destructive"
      helper="Erasing asks for your password, so a borrowed session cannot do it."
      testIdPrefix="bank-accounts-detail__evidence-erase"
      testIdSeparator="-"
      onConfirm={async (proof) => {
        if (shown !== null) await onConfirm(shown, proof);
      }}
    />
  );
}
