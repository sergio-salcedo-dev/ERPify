"use client";

import {
  useCallback,
  useRef,
  useState,
  type ComponentProps,
  type FormEvent,
  type ReactNode,
} from "react";
import { ShieldCheck, TriangleAlert } from "lucide-react";
import { FormField, Spinner } from "@/components/erpify";
import { Button } from "@/components/ui/button";
import { cn } from "@/components/cn";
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
import { HttpError } from "@/context/shared/http-client/domain/HttpError";
import { UserProblemType } from "@/context/backoffice/user/domain/UserProblemType";
import { useZodForm } from "@/context/shared/validation/infrastructure";
import {
  ConfirmCurrentPasswordSchema,
  type ConfirmCurrentPasswordFormValues,
} from "@/context/backoffice/user/application/schemas/auth/ConfirmCurrentPasswordSchema";
import {
  SECOND_FACTOR_CODE_RENEW_MESSAGE,
  SECOND_FACTOR_CODE_REQUIRED_MESSAGE,
} from "@/context/backoffice/user/application/schemas/auth/secondFactorCode";
import type { PasswordProof } from "@/context/shared/access/domain/PasswordProof";
import {
  isInvalidSecondFactorCode,
  useFocusCodeWhenAsked,
  useSecondFactorProof,
} from "@/context/shared/access/application/useSecondFactorProof";
import { SecondFactorCodeField } from "@/context/shared/access/infrastructure/ui/SecondFactorCodeField";
import type { Locale } from "@/context/shared/i18n/domain/Locale";
import { SurfaceLanguage } from "@/context/shared/i18n/infrastructure/ui/SurfaceLanguage";

const DEFAULT_HELPER = "This change asks for your password, so a borrowed session cannot make it.";

/**
 * True for the failures this dialog owns: the password typed here did not match the caller's, or the code of the
 * caller's own second factor was missing or refused. Both are field errors on the dialog, never a denial of the act.
 */
export function isRefusedPasswordProof(error: unknown): boolean {
  return (
    error instanceof HttpError &&
    (error.problem.type === UserProblemType.INVALID_CURRENT_PASSWORD ||
      isInvalidSecondFactorCode(error.problem))
  );
}

/** How the step reads: a neutral proof, or the last brake in front of an irreversible act. */
export type CurrentPasswordDialogTone = "default" | "destructive";

type FinalFocus = ComponentProps<typeof DialogContent>["finalFocus"];

interface CurrentPasswordDialogProps {
  open: boolean;
  onOpenChange: (open: boolean) => void;
  /** Runs once the close animation has finished — the moment nothing modal is left on screen. */
  onOpenChangeComplete?: (open: boolean) => void;
  /** Where focus goes when the dialog closes; the trigger by default. */
  finalFocus?: FinalFocus;
  title: string;
  description: ReactNode;
  /** Label of the confirming button, which is also its accessible name. */
  confirmLabel: string;
  /** The language `title`, `description`, `confirmLabel` and `helper` are written in, where it is not English. */
  ownerLang?: Locale;
  tone?: CurrentPasswordDialogTone;
  /** The help under the password field. */
  helper?: string;
  /**
   * The owner's testid prefix; every testid here is `<prefix><separator><element>`. The separator
   * lets a prefix that already names its surface (`bank-accounts-detail__evidence-erase`) join its
   * elements with `-` instead of opening a second `__`.
   */
  testIdPrefix: string;
  testIdSeparator?: "__" | "-";
  /**
   * Runs the write with the typed proof: the password and, when the caller holds an enabled second factor, its
   * code. Resolving closes the dialog — whether the write succeeded or the owner has already surfaced its failure
   * in its persistent error surface. Rejecting with a refused-proof `HttpError` (see {@link isRefusedPasswordProof})
   * keeps the dialog open with the message on the field it belongs to; any other rejection is a defect and goes to
   * the segment error boundary.
   */
  onConfirm: (proof: PasswordProof) => Promise<void>;
}

/**
 * The confirmation step in front of a write a borrowed session must not be able to make — changing who may
 * do what, retiring an identity, erasing a document. It collects the CALLER's current password and hands it
 * to the owner, so a stolen session cannot carry the write out on its own. A wrong password is a field error here and the dialog stays open for another try; every other failure
 * belongs to the owner's persistent `<MutationError>` (the dialog closes itself, per the action-button
 * contract), including a spent proof budget (429).
 *
 * The form lives in a child that mounts only while the dialog is open, so the typed credential exists in
 * exactly one component's state for exactly as long as the dialog is on screen: every exit — cancel, Esc, an
 * overlay click, success — discards it. The same mount is why no unhydrated form can exist to perform a
 * native GET carrying the password in the URL.
 *
 * A caller holding an enabled second factor is asked for its code beside the password (owner, 2026-11-29): the API
 * checks the password first, so a wrong password stays on the password field and a missing or refused code on the
 * code field, which appears from then on even if the session had not said the caller holds a factor.
 */
export function CurrentPasswordDialog({
  open,
  onOpenChange,
  onOpenChangeComplete,
  finalFocus,
  title,
  description,
  confirmLabel,
  ownerLang,
  tone = "default",
  helper = DEFAULT_HELPER,
  testIdPrefix,
  testIdSeparator = "__",
  onConfirm,
}: Readonly<CurrentPasswordDialogProps>) {
  // Dismissing mid-flight would orphan an attempt that has already spent a unit of the per-identity proof
  // budget — the only ceiling on guessing this password from a live session — so the dialog holds until the
  // request settles.
  const busyRef = useRef(false);

  return (
    <Dialog
      open={open}
      onOpenChange={(next: boolean) => {
        if (!next && busyRef.current) return;
        onOpenChange(next);
      }}
      onOpenChangeComplete={onOpenChangeComplete}
    >
      <SurfaceLanguage
        as={DialogContent}
        lang="en"
        className="sm:max-w-md"
        finalFocus={finalFocus}
        data-testid={`${testIdPrefix}${testIdSeparator}dialog`}
      >
        <PasswordProofForm
          title={title}
          description={description}
          confirmLabel={confirmLabel}
          ownerLang={ownerLang}
          tone={tone}
          helper={helper}
          testId={(element) => `${testIdPrefix}${testIdSeparator}${element}`}
          busyRef={busyRef}
          onConfirm={onConfirm}
          onDone={() => onOpenChange(false)}
        />
      </SurfaceLanguage>
    </Dialog>
  );
}

function PasswordProofForm({
  title,
  description,
  confirmLabel,
  ownerLang,
  tone,
  helper,
  testId,
  busyRef,
  onConfirm,
  onDone,
}: Readonly<
  Pick<
    CurrentPasswordDialogProps,
    "title" | "description" | "confirmLabel" | "ownerLang" | "onConfirm"
  > & {
    tone: CurrentPasswordDialogTone;
    helper: string;
    testId: (element: string) => string;
    busyRef: { current: boolean };
    onDone: () => void;
  }
>) {
  // A failure that is not a wrong password is not this form's to explain. Parking it here and re-throwing
  // during render hands it to the segment error boundary; throwing from the submit callback would only
  // reject a promise nobody awaits and the button would appear to do nothing.
  const [fatal, setFatal] = useState<unknown>(null);
  const { asksForCode, demandCode } = useSecondFactorProof();

  const {
    register,
    handleSubmit,
    setError,
    setValue,
    setFocus,
    formState: { errors, isSubmitting },
  } = useZodForm<ConfirmCurrentPasswordFormValues>(ConfirmCurrentPasswordSchema, {
    defaultValues: { currentPassword: "", code: "" },
  });

  const focusCode = useCallback(() => setFocus("code"), [setFocus]);
  useFocusCodeWhenAsked(asksForCode, focusCode);

  const submit = handleSubmit(async ({ currentPassword, code }) => {
    if (asksForCode && !code?.trim()) {
      setError(
        "code",
        { type: "required", message: SECOND_FACTOR_CODE_REQUIRED_MESSAGE },
        { shouldFocus: true },
      );
      return;
    }
    try {
      await onConfirm(asksForCode ? { currentPassword, code } : { currentPassword });
      onDone();
    } catch (error) {
      // A code that reached the server is spent or counted: the field is emptied so it is never resent.
      if (asksForCode) setValue("code", "");
      if (error instanceof HttpError && isInvalidSecondFactorCode(error.problem)) {
        demandCode();
        setError(
          "code",
          { type: "server", message: error.problem.detail ?? error.problem.title },
          { shouldFocus: true },
        );
        return;
      }
      if (error instanceof HttpError && isRefusedPasswordProof(error)) {
        if (asksForCode) {
          setError("code", { type: "server", message: SECOND_FACTOR_CODE_RENEW_MESSAGE });
        }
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

  // In-flight latch: `disabled` lands on the next React commit, so holding Enter in the password field
  // presents the same password twice before the button greys out, spending a second unit of the budget.
  const onSubmit = (event: FormEvent<HTMLFormElement>) => {
    if (busyRef.current) {
      event.preventDefault();
      return;
    }
    busyRef.current = true;
    // `handleSubmit` settles after a validation reject too, so releasing here rather than inside the async
    // body also frees a submit that never reached the owner.
    return submit(event).finally(() => {
      busyRef.current = false;
    });
  };

  if (fatal !== null) throw fatal;

  const destructive = tone === "destructive";

  return (
    <form onSubmit={onSubmit} className="flex flex-col gap-4" noValidate>
      <DialogHeader>
        <div className="flex items-start gap-3">
          <span
            className={cn(
              "flex size-10 shrink-0 items-center justify-center rounded-full",
              destructive ? "bg-destructive/10 text-destructive" : "bg-primary/10 text-primary",
            )}
            aria-hidden="true"
          >
            {destructive ? (
              <TriangleAlert className="size-5" />
            ) : (
              <ShieldCheck className="size-5" />
            )}
          </span>
          <div className="flex flex-1 flex-col gap-2">
            <DialogTitle className="text-lg" lang={ownerLang}>
              {title}
            </DialogTitle>
            <DialogDescription
              className="text-base leading-relaxed"
              lang={ownerLang}
              data-testid={testId("message")}
            >
              {description}
            </DialogDescription>
          </div>
        </div>
      </DialogHeader>

      <FormField
        name="currentPassword"
        label="Your current password"
        required
        error={errors.currentPassword?.message}
        helper={<span lang={ownerLang}>{helper}</span>}
      >
        <PasswordInput
          autoComplete="current-password"
          defaultRevealed={false}
          toggleTestId={testId("password-toggle")}
          {...register("currentPassword")}
          data-testid={testId("password")}
        />
      </FormField>

      {asksForCode ? (
        <SecondFactorCodeField
          error={errors.code?.message}
          helper="The code from your own authenticator app, or one of your recovery codes."
          testId={testId("code")}
          {...register("code")}
        />
      ) : null}

      <DialogFooter>
        <DialogClose
          render={
            <Button
              type="button"
              variant="ghost"
              disabled={isSubmitting}
              aria-label="Cancel"
              title="Cancel"
              data-testid={testId("cancel")}
            >
              Cancel
            </Button>
          }
        />
        <Button
          type="submit"
          variant={destructive ? "destructive" : "default"}
          disabled={isSubmitting}
          data-icon={isSubmitting ? "inline-start" : undefined}
          lang={isSubmitting ? undefined : ownerLang}
          aria-label={confirmLabel}
          title={confirmLabel}
          data-testid={testId("confirm")}
        >
          {isSubmitting ? (
            <>
              <Spinner className="size-4" testId={testId("confirm-spinner")} />
              Working…
            </>
          ) : (
            confirmLabel
          )}
        </Button>
      </DialogFooter>
    </form>
  );
}
