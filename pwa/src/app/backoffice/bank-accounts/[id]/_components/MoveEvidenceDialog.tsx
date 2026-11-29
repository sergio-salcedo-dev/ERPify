"use client";

import { useCallback, useRef, useState } from "react";
import { ArrowRightLeft, Search } from "lucide-react";
import { container } from "@/context/shared/dependency-injection/infrastructure/Container";
import type { LookupBankAccountByIban } from "@/context/backoffice/bankaccount/application/LookupBankAccountByIban";
import {
  BankAccountIbanLookupSchema,
  type BankAccountIbanLookupFormValues,
} from "@/context/backoffice/bankaccount/application/schemas/BankAccountIbanLookupSchema";
import type { BankAccountEvidence } from "@/context/backoffice/bankaccount/domain/BankAccountEvidence";
import type { BankAccountCollectionRow } from "@/context/backoffice/bankaccount/domain/BankAccountCollectionRow";
import type { ProblemDetails } from "@/context/shared/error/domain/ProblemDetails";
import { HttpError } from "@/context/shared/http-client/domain/HttpError";
import { HttpStatus } from "@/context/shared/http-client/domain/HttpStatus";
import { useZodForm } from "@/context/shared/validation/infrastructure";
import { FormField, MutationError, Spinner } from "@/components/erpify";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from "@/components/ui/dialog";
import { maskIban } from "../../../banks/[id]/accounts/_components/IbanCell";

/**
 * Moves one piece of evidence onto another account, in two steps: find the account by its IBAN,
 * then confirm. A link is never removed, only moved — the correction for a document filed against
 * the wrong account — and the dialog says plainly that the document itself does not change and is
 * not erased. The IBAN is financial PII: it travels in the lookup's POST body only, is shown
 * masked once found, and never reaches a URL, a toast or a test id.
 *
 * A well-formed IBAN with no match is a normal search outcome rendered inline; a lookup that fails
 * is reported here, since nothing has been changed yet. The move itself is the owner's: the dialog
 * closes itself on either outcome and the owner reports a failure in its persistent surface.
 */
export function MoveEvidenceDialog({
  target,
  accountId,
  onClose,
  onConfirm,
}: Readonly<{
  /** The evidence to move; `null` keeps the dialog closed. */
  target: BankAccountEvidence | null;
  /** The account the evidence is on now. */
  accountId: string;
  onClose: () => void;
  /** Moves `target` onto `targetAccountId`; resolves once the owner has handled the outcome. */
  onConfirm: (target: BankAccountEvidence, targetAccountId: string) => Promise<void>;
}>) {
  const [found, setFound] = useState<BankAccountCollectionRow | null>(null);
  const [notFound, setNotFound] = useState(false);
  const [lookupProblem, setLookupProblem] = useState<ProblemDetails | null>(null);
  const [submitting, setSubmitting] = useState(false);
  const name = target?.documentName ?? "Unnamed document";

  // Only the outcome of the latest lookup is applied: a response arriving after a newer submit, or
  // after the dialog closed, is discarded.
  const latestRequestId = useRef(0);

  const {
    register,
    handleSubmit,
    reset,
    formState: { errors, isSubmitting },
  } = useZodForm<BankAccountIbanLookupFormValues>(BankAccountIbanLookupSchema, {
    defaultValues: { iban: "" },
  });

  const clearResult = useCallback((): void => {
    setFound(null);
    setNotFound(false);
    setLookupProblem(null);
  }, []);

  const close = useCallback((): void => {
    latestRequestId.current += 1;
    clearResult();
    reset({ iban: "" });
    onClose();
  }, [clearResult, onClose, reset]);

  const submitLookup = useCallback(
    async (values: BankAccountIbanLookupFormValues): Promise<void> => {
      const requestId = ++latestRequestId.current;
      clearResult();
      try {
        const useCase = container.get<LookupBankAccountByIban>("BackOfficeLookupBankAccountByIban");
        const account = await useCase.run(values.iban);
        if (requestId !== latestRequestId.current) return;
        setFound(account);
      } catch (err) {
        if (requestId !== latestRequestId.current) return;
        if (!(err instanceof HttpError)) throw err;
        if (err.problem.status === HttpStatus.NOT_FOUND) {
          setNotFound(true);
          return;
        }
        setLookupProblem(err.problem);
      }
    },
    [clearResult],
  );

  async function handleConfirm(): Promise<void> {
    if (target === null || found === null || submitting) return;
    setSubmitting(true);
    try {
      await onConfirm(target, found.id);
    } finally {
      setSubmitting(false);
      close();
    }
  }

  const sameAccount = found !== null && found.id === accountId;

  return (
    <Dialog
      open={target !== null}
      onOpenChange={(open) => {
        if (!open && !submitting) close();
      }}
    >
      <DialogContent
        className="sm:max-w-md"
        data-testid="bank-accounts-detail__evidence-move-dialog"
      >
        <DialogHeader>
          <DialogTitle className="text-lg">Move evidence</DialogTitle>
          <DialogDescription
            className="text-base leading-relaxed"
            data-testid="bank-accounts-detail__evidence-move-message"
          >
            <span className="text-foreground font-semibold break-words">{name}</span> will become
            evidence of the account you choose instead of this one. The document itself does not
            change and is not erased.
          </DialogDescription>
        </DialogHeader>

        {found === null ? (
          <form
            onSubmit={(event) => {
              void handleSubmit(submitLookup)(event);
            }}
            className="bank-accounts-evidence-move__lookup flex flex-col gap-2"
            noValidate
          >
            <div className="flex items-start gap-2">
              <FormField
                name="iban"
                label="IBAN of the account to move it to"
                error={errors.iban?.message}
                className="min-w-0 flex-1"
              >
                <Input
                  {...register("iban")}
                  placeholder="e.g. DE89370400440532013000"
                  autoComplete="off"
                  disabled={isSubmitting}
                  data-testid="bank-accounts-detail__evidence-move-iban"
                />
              </FormField>
              <Button
                type="submit"
                variant="outline"
                size="icon"
                disabled={isSubmitting}
                aria-label="Find account"
                title="Find the account by its IBAN"
                className="mt-6"
                data-testid="bank-accounts-detail__evidence-move-find"
              >
                {isSubmitting ? (
                  <Spinner className="size-4" />
                ) : (
                  <Search className="size-4" aria-hidden="true" />
                )}
                <span className="sr-only">Find account</span>
              </Button>
            </div>

            {notFound ? (
              <output
                className="text-muted-foreground text-sm"
                data-testid="bank-accounts-detail__evidence-move-not-found"
              >
                No account has that IBAN.
              </output>
            ) : null}

            {lookupProblem === null ? null : (
              <MutationError
                problem={lookupProblem}
                onDismiss={() => setLookupProblem(null)}
                testId="bank-accounts-detail__evidence-move-lookup-error"
              />
            )}
          </form>
        ) : (
          <div
            className="bank-accounts-evidence-move__found border-border space-y-1 rounded-md border p-3 text-sm"
            data-testid="bank-accounts-detail__evidence-move-found"
          >
            <p className="text-foreground font-semibold break-words">{found.holderName}</p>
            <p className="text-muted-foreground break-words">{found.bankName}</p>
            <p className="text-muted-foreground font-mono">{maskIban(found.iban)}</p>
            {sameAccount ? (
              <p
                className="text-muted-foreground pt-1"
                data-testid="bank-accounts-detail__evidence-move-same-account"
              >
                This evidence is already on this account.
              </p>
            ) : null}
          </div>
        )}

        <DialogFooter>
          <Button
            variant="ghost"
            onClick={close}
            disabled={submitting}
            aria-label="Cancel"
            title="Keep this evidence where it is"
            data-testid="bank-accounts-detail__evidence-move-cancel"
          >
            Cancel
          </Button>
          {found === null ? null : (
            <Button
              variant="outline"
              onClick={clearResult}
              disabled={submitting}
              aria-label="Back"
              title="Look up another account"
              data-testid="bank-accounts-detail__evidence-move-back"
            >
              Back
            </Button>
          )}
          {found === null || sameAccount ? null : (
            <Button
              onClick={() => void handleConfirm()}
              disabled={submitting}
              aria-label="Confirm move"
              title={`Move ${name} to the account of ${found.holderName}`}
              data-testid="bank-accounts-detail__evidence-move-confirm"
            >
              {submitting ? (
                <Spinner className="size-4" />
              ) : (
                <ArrowRightLeft className="size-4" aria-hidden="true" />
              )}
              {submitting ? "Moving…" : "Move"}
            </Button>
          )}
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
