"use client";

import { useState } from "react";
import { Unlink } from "lucide-react";
import type { BankAccountEvidence } from "@/context/backoffice/bankaccount/domain/BankAccountEvidence";
import { Spinner } from "@/components/erpify";
import { Button } from "@/components/ui/button";
import {
  Dialog,
  DialogClose,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from "@/components/ui/dialog";

/**
 * Confirms detaching one piece of evidence. It says plainly what the act does NOT do: the document
 * stays filed and is not erased. The dialog closes itself on either outcome; the owner reports a
 * failure in its persistent error surface, never here.
 */
export function DetachEvidenceDialog({
  target,
  onClose,
  onConfirm,
}: Readonly<{
  /** The evidence to detach; `null` keeps the dialog closed. */
  target: BankAccountEvidence | null;
  onClose: () => void;
  /** Detaches `target`; resolves once the owner has handled the outcome, success or failure. */
  onConfirm: (target: BankAccountEvidence) => Promise<void>;
}>) {
  const [submitting, setSubmitting] = useState(false);
  const name = target?.documentName ?? "Unnamed document";

  async function handleConfirm(): Promise<void> {
    if (target === null || submitting) return;
    setSubmitting(true);
    try {
      await onConfirm(target);
    } finally {
      setSubmitting(false);
      onClose();
    }
  }

  return (
    <Dialog
      open={target !== null}
      onOpenChange={(open) => {
        if (!open && !submitting) onClose();
      }}
    >
      <DialogContent
        className="sm:max-w-md"
        data-testid="bank-accounts-detail__evidence-detach-dialog"
      >
        <DialogHeader>
          <DialogTitle className="text-lg">Detach evidence</DialogTitle>
          <DialogDescription
            className="text-base leading-relaxed"
            data-testid="bank-accounts-detail__evidence-detach-message"
          >
            <span className="text-foreground font-semibold break-words">{name}</span> will no longer
            be evidence of this account. The document stays filed and is not erased; it can be
            attached again later.
          </DialogDescription>
        </DialogHeader>
        <DialogFooter>
          <DialogClose
            render={
              <Button
                variant="ghost"
                disabled={submitting}
                aria-label="Cancel"
                title="Keep this evidence attached"
                data-testid="bank-accounts-detail__evidence-detach-cancel"
              >
                Cancel
              </Button>
            }
          />
          <Button
            variant="destructive"
            onClick={() => void handleConfirm()}
            disabled={submitting}
            aria-label="Confirm detach"
            title={`Detach ${name} from this account`}
            data-testid="bank-accounts-detail__evidence-detach-confirm"
          >
            {submitting ? (
              <Spinner className="size-4" />
            ) : (
              <Unlink className="size-4" aria-hidden="true" />
            )}
            {submitting ? "Detaching…" : "Detach"}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
