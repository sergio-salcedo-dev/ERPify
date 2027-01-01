"use client";

import { useRef, useState, type RefObject } from "react";
import { useTranslations } from "next-intl";
import { TriangleAlert } from "lucide-react";
import { SLOT, SlottedMessage, Spinner } from "@/components/erpify";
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
import { container } from "@/context/shared/dependency-injection/infrastructure/Container";
import { RevokeInvitation } from "@/context/backoffice/user/application/RevokeInvitation";
import { HttpError } from "@/context/shared/http-client/domain/HttpError";
import { isOutcomeUnknown } from "@/context/shared/http-client/domain/isOutcomeUnknown";
import { toastNotifier } from "@/context/shared/notification/infrastructure/Toast";
import type { ProblemDetails } from "@/context/shared/error/domain/ProblemDetails";

interface RevokeInvitationButtonProps {
  userId: string;
  email: string;
  /** Parent-controlled: the row's `⋯` menu item opens it, so this renders no trigger of its own. */
  open: boolean;
  onOpenChange: (open: boolean) => void;
  /** Runs after the invitation is withdrawn; the owner re-reads the register. */
  onRevoked: () => void;
  /**
   * Runs when the withdrawal fails. The dialog closes itself and the owner surfaces the problem in a
   * persistent `<MutationError>` anchored to the mutation's origin — errors never render inside the dialog.
   */
  onError: (problem: ProblemDetails) => void;
  /**
   * Where focus goes after a successful revocation, because the control that opened the dialog does not
   * survive it: a revoked invitation leaves the register, and its row with it. Only on success: a cancel
   * still returns to its trigger, and a failure belongs to the `<MutationError>` that takes focus itself.
   */
  focusOnRevoked: RefObject<HTMLElement | null>;
}

/**
 * Confirmation for withdrawing a pending invitation, following the destructive-action contract of
 * `<DeleteResourceButton>` without reusing it: that primitive speaks deletion in its title, its confirm label
 * and its failure toast, and a revocation deletes nobody: it retires a live accept token, and there was no account
 * behind it. Copy that says otherwise on an irreversible control is the defect, so the shape is shared and the words
 * are its own.
 */
export function RevokeInvitationButton({
  userId,
  email,
  open,
  onOpenChange,
  onRevoked,
  onError,
  focusOnRevoked,
}: Readonly<RevokeInvitationButtonProps>) {
  const t = useTranslations("users");
  const [revoking, setRevoking] = useState(false);
  // Read once, when the closing dialog restores focus — a ref, not state, because the value is consulted
  // after the render that closed the dialog has already committed.
  const revokedRef = useRef(false);
  // Set synchronously, where state waits for a render: it stops a second confirm, and holds the dialog meanwhile.
  const inFlightRef = useRef(false);

  const onConfirm = async (): Promise<void> => {
    if (inFlightRef.current) return;
    inFlightRef.current = true;
    setRevoking(true);
    try {
      await container.get<RevokeInvitation>("BackOfficeRevokeInvitation").run(userId);
      revokedRef.current = true;
      onOpenChange(false);
      toastNotifier.success(t("revoke.done"), { description: email });
      onRevoked();
    } catch (err) {
      if (!(err instanceof HttpError)) throw err;
      revokedRef.current = false;
      onOpenChange(false);
      onError(err.problem);
      toastNotifier.error(isOutcomeUnknown(err.problem) ? t("revoke.unknown") : t("revoke.failed"));
    } finally {
      inFlightRef.current = false;
      setRevoking(false);
    }
  };

  return (
    <Dialog
      open={open}
      onOpenChange={(next) => {
        if (!next && inFlightRef.current) return;
        onOpenChange(next);
      }}
    >
      <DialogContent
        className="sm:max-w-md"
        finalFocus={() => (revokedRef.current ? focusOnRevoked.current : true)}
        data-testid="user-revoke-invitation__dialog"
      >
        <DialogHeader>
          <div className="flex items-start gap-3">
            <span
              className="bg-destructive/10 text-destructive flex size-10 shrink-0 items-center justify-center rounded-full"
              aria-hidden="true"
            >
              <TriangleAlert className="size-5" />
            </span>
            <div className="flex min-w-0 flex-1 flex-col gap-2">
              <DialogTitle className="text-lg">{t("revoke.action")}</DialogTitle>
              <DialogDescription className="text-base leading-relaxed">
                <SlottedMessage message={t("revoke.body", { email: SLOT })}>
                  <span className="text-foreground font-semibold wrap-anywhere">{email}</span>
                </SlottedMessage>
              </DialogDescription>
            </div>
          </div>
        </DialogHeader>

        <DialogFooter>
          <DialogClose
            render={
              <Button
                variant="ghost"
                disabled={revoking}
                aria-label={t("revoke.cancelLabel")}
                title={t("revoke.cancelLabel")}
                data-testid="user-revoke-invitation__cancel"
              >
                {t("revoke.cancel")}
              </Button>
            }
          />
          <Button
            variant="destructive"
            onClick={() => void onConfirm()}
            disabled={revoking}
            data-icon={revoking ? "inline-start" : undefined}
            aria-label={t("revoke.confirmLabel")}
            title={t("revoke.confirmHint", { email })}
            data-testid="user-revoke-invitation__confirm"
          >
            {revoking ? (
              <>
                <Spinner className="size-4" testId="user-revoke-invitation__spinner" />
                {t("revoke.revoking")}
              </>
            ) : (
              t("revoke.action")
            )}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
