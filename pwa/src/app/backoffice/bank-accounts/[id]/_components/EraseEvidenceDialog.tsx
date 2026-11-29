"use client";

import { useRef, useState, type FormEvent } from "react";
import { TriangleAlert } from "lucide-react";
import type { BankAccountEvidence } from "@/context/backoffice/bankaccount/domain/BankAccountEvidence";
import { UserProblemType } from "@/context/backoffice/user/domain/UserProblemType";
import {
  ConfirmCurrentPasswordSchema,
  type ConfirmCurrentPasswordFormValues,
} from "@/context/backoffice/user/application/schemas/auth/ConfirmCurrentPasswordSchema";
import { HttpError } from "@/context/shared/http-client/domain/HttpError";
import { useZodForm } from "@/context/shared/validation/infrastructure";
import { FormField, Spinner } from "@/components/erpify";
import { Button } from "@/components/ui/button";
import { PasswordInput } from "@/components/ui/PasswordInput";
import {
  Dialog,
  DialogClose,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from "@/components/ui/dialog";

/** True for the one failure this dialog owns: the password typed here did not match the caller's. */
export function isInvalidCurrentPassword(error: unknown): error is HttpError {
  return (
    error instanceof HttpError && error.problem.type === UserProblemType.INVALID_CURRENT_PASSWORD
  );
}

type Confirm = (target: BankAccountEvidence, currentPassword: string) => Promise<void>;

/**
 * Confirms erasing a document filed by mistake, the one correction a misfiled piece of evidence has:
 * its link never changes account, so the document is erased and the right original filed again on
 * the correct account. It says plainly that the erasure is permanent, and asks for the caller's
 * current password so a borrowed session cannot erase anything.
 *
 * A wrong password is a field error here and the dialog stays open for another try; every other
 * outcome closes it, and the owner reports a failure in its persistent error surface. The form
 * mounts only while the dialog is open, so the typed password lives in one component's state for
 * exactly as long as the dialog is on screen.
 */
export function EraseEvidenceDialog({
  target,
  onClose,
  onConfirm,
}: Readonly<{
  /** The evidence whose document is erased; `null` keeps the dialog closed. */
  target: BankAccountEvidence | null;
  onClose: () => void;
  /**
   * Erases `target`'s document. Resolving closes the dialog, whether the erasure succeeded or the
   * owner has already reported its failure; rejecting with a wrong-password `HttpError` keeps it
   * open with the message on the field.
   */
  onConfirm: Confirm;
}>) {
  // Dismissing mid-flight would orphan an attempt that has already spent a unit of the per-identity
  // proof budget, so the dialog holds until the request settles.
  const busyRef = useRef(false);

  return (
    <Dialog
      open={target !== null}
      onOpenChange={(open) => {
        if (!open && !busyRef.current) onClose();
      }}
    >
      <DialogContent
        className="sm:max-w-md"
        data-testid="bank-accounts-detail__evidence-erase-dialog"
      >
        {target === null ? null : (
          <EraseForm target={target} busyRef={busyRef} onConfirm={onConfirm} onDone={onClose} />
        )}
      </DialogContent>
    </Dialog>
  );
}

function EraseForm({
  target,
  busyRef,
  onConfirm,
  onDone,
}: Readonly<{
  target: BankAccountEvidence;
  busyRef: { current: boolean };
  onConfirm: Confirm;
  onDone: () => void;
}>) {
  // A failure the owner did not handle is a defect: re-thrown during render, it reaches the segment
  // error boundary instead of rejecting a promise nobody awaits.
  const [fatal, setFatal] = useState<unknown>(null);
  const name = target.documentName ?? "Unnamed document";

  const {
    register,
    handleSubmit,
    setError,
    formState: { errors, isSubmitting },
  } = useZodForm<ConfirmCurrentPasswordFormValues>(ConfirmCurrentPasswordSchema, {
    defaultValues: { currentPassword: "" },
  });

  const submit = handleSubmit(async ({ currentPassword }) => {
    try {
      await onConfirm(target, currentPassword);
      onDone();
    } catch (error) {
      if (isInvalidCurrentPassword(error)) {
        setError(
          "currentPassword",
          { type: "server", message: error.problem.detail ?? error.problem.title },
          { shouldFocus: true },
        );
        return;
      }
      setFatal(() => error);
    }
  });

  // `disabled` lands on the next commit, so a held Enter would present the same password twice and
  // spend a second unit of the budget; the latch stops the second submit.
  const onSubmit = (event: FormEvent<HTMLFormElement>) => {
    if (busyRef.current) {
      event.preventDefault();
      return;
    }
    busyRef.current = true;
    return submit(event).finally(() => {
      busyRef.current = false;
    });
  };

  if (fatal !== null) throw fatal;

  return (
    <form onSubmit={onSubmit} className="flex flex-col gap-4" noValidate>
      <DialogHeader>
        <div className="flex items-start gap-3">
          <span
            className="bg-destructive/10 text-destructive flex size-10 shrink-0 items-center justify-center rounded-full"
            aria-hidden="true"
          >
            <TriangleAlert className="size-5" />
          </span>
          <div className="flex flex-1 flex-col gap-2">
            <DialogTitle className="text-lg">Erase this document</DialogTitle>
            <DialogDescription
              className="text-base leading-relaxed"
              data-testid="bank-accounts-detail__evidence-erase-message"
            >
              <span className="text-foreground font-semibold break-words">{name}</span> will be
              erased for good and cannot be recovered, not even from a backup. Do this only for a
              document filed by mistake; you can then file the right original on the correct
              account.
            </DialogDescription>
          </div>
        </div>
      </DialogHeader>

      <FormField
        name="currentPassword"
        label="Your current password"
        required
        error={errors.currentPassword?.message}
        helper="Erasing asks for your password, so a borrowed session cannot do it."
      >
        <PasswordInput
          autoComplete="current-password"
          defaultRevealed={false}
          toggleTestId="bank-accounts-detail__evidence-erase-password-toggle"
          {...register("currentPassword")}
          data-testid="bank-accounts-detail__evidence-erase-password"
        />
      </FormField>

      <DialogFooter>
        <DialogClose
          render={
            <Button
              type="button"
              variant="ghost"
              disabled={isSubmitting}
              aria-label="Cancel"
              title="Keep this document"
              data-testid="bank-accounts-detail__evidence-erase-cancel"
            >
              Cancel
            </Button>
          }
        />
        <Button
          type="submit"
          variant="destructive"
          disabled={isSubmitting}
          aria-label="Confirm erase"
          title={`Erase ${name} for good`}
          data-testid="bank-accounts-detail__evidence-erase-confirm"
        >
          {isSubmitting ? (
            <Spinner className="size-4" />
          ) : (
            <TriangleAlert className="size-4" aria-hidden="true" />
          )}
          {isSubmitting ? "Erasing…" : "Erase permanently"}
        </Button>
      </DialogFooter>
    </form>
  );
}
