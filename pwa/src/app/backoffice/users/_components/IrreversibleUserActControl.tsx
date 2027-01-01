"use client";

import { useState } from "react";
import Link from "next/link";
import { useRouter } from "next/navigation";
import { TriangleAlert } from "lucide-react";
import { MutationError, SlottedMessage } from "@/components/erpify";
import { cn } from "@/components/cn";
import { Button } from "@/components/ui/button";
import { buttonVariants } from "@/components/ui/button-variants";
import {
  Dialog,
  DialogClose,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
  DialogTrigger,
} from "@/components/ui/dialog";
import type { User } from "@/context/backoffice/user/domain/User";
import { Permission } from "@/context/shared/access/domain/Permission";
import { Can } from "@/context/shared/access/infrastructure/ui";
import { useSession } from "@/context/shared/access/application/useSession";
import { HttpError } from "@/context/shared/http-client/domain/HttpError";
import { isOutcomeUnknown } from "@/context/shared/http-client/domain/isOutcomeUnknown";
import type { PasswordProof } from "@/context/shared/access/domain/PasswordProof";
import { toastNotifier } from "@/context/shared/notification/infrastructure/Toast";
import { safeHref } from "@/context/shared/navigation/domain/safeHref";
import type { ProblemDetails } from "@/context/shared/error/domain/ProblemDetails";
import { userRoutes } from "../_lib/userRoutes";
import { isOwnIdentity } from "../_lib/isOwnIdentity";
import {
  CurrentPasswordDialog,
  isRefusedPasswordProof,
} from "@/app/backoffice/_components/CurrentPasswordDialog";

const INPUT_CLASS =
  "border-border bg-background text-foreground focus-visible:ring-ring h-9 any-pointer-coarse:h-11 w-full rounded-md border px-2 text-sm focus-visible:ring-2 focus-visible:outline-none";

/** What the act says, resolved by whoever offers it. `type` and `consequence` hold a {@link SLOT} where the email goes. */
export interface IrreversibleUserActWords {
  title: string;
  self: string;
  purpose: string;
  action: string;
  actionHint: string;
  question: string;
  consequence: string;
  type: string;
  cancel: string;
  cancelLabel: string;
  continue: string;
  continueLabel: string;
  continueHint: string;
  proofTitle: string;
  proofBody: string;
  confirm: string;
  done: string;
  failed: string;
  unknown: string;
  unknownDetail: string;
  back: string;
}

interface IrreversibleUserActControlProps {
  /** Names the test ids: `user-<act>`. */
  act: "erase" | "remove";
  words: IrreversibleUserActWords;
  user: User;
  run: (id: string, proof: PasswordProof) => Promise<void>;
}

/**
 * An act on a person that cannot be undone, gated by `users.erase`. A destructive visual language and a
 * type-to-confirm gate (the confirm button stays disabled until the operator retypes the user's email) set it apart
 * from the lifecycle {@link UserStatusControl}, so it can never be confused with a suspension. Two distinct brakes,
 * not one: retyping the email proves the operator read WHO goes, and the {@link CurrentPasswordDialog} that follows
 * proves the session is theirs, so a borrowed one cannot do it. On success it redirects to the list (the detail is
 * now a 404); on a mapped `HttpError` the dialogs close and the problem surfaces in the persistent
 * {@link MutationError}, never inline, except a wrong password, which stays on its field for another try. When no
 * answer arrived the act may have been done, so it is not called a failure and the list is offered to look in.
 *
 * On the operator's own identity it offers no trigger: the API refuses both acts aimed at oneself, so the section
 * says another administrator performs it.
 */
export function IrreversibleUserActControl({
  act,
  words,
  user,
  run,
}: Readonly<IrreversibleUserActControlProps>) {
  const testId = `user-${act}`;
  const router = useRouter();
  const [open, setOpen] = useState(false);
  const [confirmText, setConfirmText] = useState("");
  const [problem, setProblem] = useState<ProblemDetails | null>(null);
  const [proving, setProving] = useState(false);
  // The person is gone although the page that names them stays until the list arrives.
  const [done, setDone] = useState(false);

  const { session } = useSession();

  const outcomeUnknown = problem !== null && isOutcomeUnknown(problem);
  const confirmed = confirmText.trim() === user.email;

  function onOpenChange(next: boolean): void {
    setOpen(next);
    if (!next) setConfirmText("");
  }

  // Leaving the password step by any route discards the retyped email too: otherwise reopening the first dialog
  // would show "Continue" already enabled, and the which-identity brake would have been passed once for good.
  function onProofOpenChange(next: boolean): void {
    setProving(next);
    if (!next) setConfirmText("");
  }

  // The email gate hands over to the password step; nothing is sent until that step confirms.
  const onEmailConfirmed = (): void => {
    if (!confirmed) return;
    setOpen(false);
    setProving(true);
  };

  // A refused proof (a wrong password, a missing or refused code) is the dialog's to show on its field, so it is handed back; every other failure is
  // surfaced here and the dialog closes behind it.
  const perform = async (proof: PasswordProof): Promise<void> => {
    try {
      await run(user.id, proof);
      setProblem(null);
      setDone(true);
      toastNotifier.success(words.done, { description: user.email });
      router.push(safeHref(userRoutes.list));
    } catch (err) {
      if (!(err instanceof HttpError)) throw err;
      if (isRefusedPasswordProof(err)) throw err;
      setConfirmText("");
      setProblem(err.problem);
      toastNotifier.error(isOutcomeUnknown(err.problem) ? words.unknown : words.failed);
    }
  };

  if (isOwnIdentity(session, user.id)) {
    return (
      <Can permission={Permission.USERS_ERASE}>
        <section className={cn(testId, "border-destructive/40 space-y-1 rounded-md border p-4")}>
          <h2 className="text-foreground text-base font-semibold">{words.title}</h2>
          <p className="text-muted-foreground text-sm" data-testid={`${testId}__self`}>
            {words.self}
          </p>
        </section>
      </Can>
    );
  }

  const typeToConfirm = (
    <SlottedMessage message={words.type}>
      <span className="text-foreground font-medium wrap-anywhere">{user.email}</span>
    </SlottedMessage>
  );

  return (
    <Can permission={Permission.USERS_ERASE}>
      <section
        className={cn(testId, "border-destructive/40 space-y-3 rounded-md border p-4")}
        data-testid={testId}
      >
        <div className="space-y-1">
          <h2 className="text-foreground text-base font-semibold">{words.title}</h2>
          <p className="text-muted-foreground text-sm">{words.purpose}</p>
        </div>

        {problem ? (
          <MutationError
            problem={problem}
            words={
              outcomeUnknown ? { title: words.unknown, detail: words.unknownDetail } : undefined
            }
            action={
              outcomeUnknown ? (
                <Link
                  href={safeHref(userRoutes.list)}
                  className={cn(buttonVariants({ variant: "outline", size: "sm" }))}
                  data-testid={`${testId}__back`}
                >
                  {words.back}
                </Link>
              ) : undefined
            }
            onDismiss={() => setProblem(null)}
            testId={`${testId}__error`}
          />
        ) : null}

        <Dialog open={open} onOpenChange={onOpenChange}>
          <DialogTrigger
            render={
              <Button
                variant="destructive"
                size="sm"
                disabled={done}
                data-icon="inline-start"
                data-testid={`${testId}__trigger`}
                aria-label={words.action}
                title={words.actionHint}
              >
                <TriangleAlert className="size-3.5" aria-hidden="true" />
                {words.title}
              </Button>
            }
          />
          <DialogContent className="sm:max-w-md" data-testid={`${testId}__dialog`}>
            <DialogHeader>
              <div className="flex items-start gap-3">
                <span
                  className="bg-destructive/10 text-destructive flex size-10 shrink-0 items-center justify-center rounded-full"
                  aria-hidden="true"
                >
                  <TriangleAlert className="size-5" />
                </span>
                <div className="flex min-w-0 flex-1 flex-col gap-2">
                  <DialogTitle className="text-lg">{words.question}</DialogTitle>
                  <DialogDescription className="text-base leading-relaxed">
                    <SlottedMessage message={words.consequence}>
                      <span className="text-foreground font-semibold wrap-anywhere">
                        {user.email}
                      </span>
                    </SlottedMessage>
                  </DialogDescription>
                </div>
              </div>
            </DialogHeader>

            <form
              id={`${testId}__confirm-form`}
              className="space-y-2"
              noValidate
              onSubmit={(event) => {
                event.preventDefault();
                onEmailConfirmed();
              }}
            >
              <label htmlFor={`${testId}__confirm-input`} className="text-muted-foreground text-sm">
                {typeToConfirm}
              </label>
              <input
                id={`${testId}__confirm-input`}
                type="text"
                autoComplete="off"
                autoCapitalize="none"
                spellCheck={false}
                className={INPUT_CLASS}
                value={confirmText}
                onChange={(event) => setConfirmText(event.target.value)}
                data-testid={`${testId}__confirm-input`}
              />
            </form>

            <DialogFooter>
              <DialogClose
                render={
                  <Button
                    variant="ghost"
                    aria-label={words.cancelLabel}
                    title={words.cancelLabel}
                    data-testid={`${testId}__cancel`}
                  >
                    {words.cancel}
                  </Button>
                }
              />
              <Button
                type="submit"
                form={`${testId}__confirm-form`}
                variant="destructive"
                disabled={!confirmed}
                aria-label={words.continueLabel}
                title={words.continueHint}
                data-testid={`${testId}__confirm`}
              >
                {words.continue}
              </Button>
            </DialogFooter>
          </DialogContent>
        </Dialog>
      </section>
      <CurrentPasswordDialog
        open={proving}
        onOpenChange={onProofOpenChange}
        title={words.proofTitle}
        description={words.proofBody}
        confirmLabel={words.confirm}
        testIdPrefix={`${testId}-proof`}
        onConfirm={perform}
      />
    </Can>
  );
}
