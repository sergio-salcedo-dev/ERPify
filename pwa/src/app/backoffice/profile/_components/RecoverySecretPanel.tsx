"use client";

import { useRef, useState, type ReactNode } from "react";
import { useTranslations } from "next-intl";
import { LifeBuoy, TriangleAlert } from "lucide-react";
import {
  AsyncBoundary,
  CopyButton,
  FormField,
  MutationError,
  unknownOutcomeWords,
  Spinner,
  StatusBadge,
} from "@/components/erpify";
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
  DialogTrigger,
} from "@/components/ui/dialog";
import { toastNotifier } from "@/context/shared/notification/infrastructure/Toast";
import { useUnsavedWork } from "@/context/shared/navigation/application/useUnsavedWork";
import { useDateTimeProvider } from "@/context/shared/date-time-provider/infrastructure/useDateTimeProvider";
import { useRecoverySecret } from "@/context/shared/access/application/useRecoverySecret";
import { useFieldError } from "@/context/backoffice/user/infrastructure/ui/useFieldError";
import { useZodForm } from "@/context/shared/validation/infrastructure";
import {
  RevokeRecoverySecretSchema,
  type RevokeRecoverySecretFormValues,
} from "@/context/backoffice/user/application/schemas/auth/RevokeRecoverySecretSchema";
import type {
  MintedRecoverySecret,
  RecoverySecretStatus,
} from "@/context/shared/access/domain/RecoverySecret";
import type { ProblemDetails } from "@/context/shared/error/domain/ProblemDetails";
import type { PasswordProof } from "@/context/shared/access/domain/PasswordProof";
import { SECOND_FACTOR_CODE_REQUIRED_MESSAGE } from "@/context/backoffice/user/application/schemas/auth/secondFactorCode";
import {
  isInvalidSecondFactorCode,
  useSecondFactorProof,
} from "@/context/shared/access/application/useSecondFactorProof";
import { SecondFactorCodeField } from "@/context/shared/access/infrastructure/ui/SecondFactorCodeField";
import { ConcealedSecret } from "@/app/backoffice/_components/ConcealedSecret";
import { MintRecoverySecretForm } from "./MintRecoverySecretForm";

/** An account holds at most one secret; a second mint is refused with this problem type. */
const RECOVERY_SECRET_ALREADY_EXISTS = "recovery-secret-already-exists";

/**
 * The signed-in account's recovery secret: whether one exists, when it was minted, when it
 * expires, and the two actions that change that. It is the only way back in if the account is
 * ever locked out, because this installation ships with one administrator and no shell.
 *
 * The plaintext lives in this component's state for the length of the confirmation view and
 * nowhere else — not storage, not a URL, not a link. Leaving that view discards it, which is
 * why the view says so before the user can leave it.
 */
export function RecoverySecretPanel() {
  const t = useTranslations("profile");
  const {
    state,
    status,
    problem,
    revoking,
    revokeProblem,
    revoke,
    applyMinted,
    dismissRevokeProblem,
    reload,
  } = useRecoverySecret();
  const [minted, setMinted] = useState<MintedRecoverySecret | null>(null);
  const [mintProblem, setMintProblem] = useState<ProblemDetails | null>(null);

  // Each of these acts takes its own button off the screen, so the focus goes to the panel it was in.
  const headingRef = useRef<HTMLHeadingElement>(null);
  const focusHeading = (): void => headingRef.current?.focus();

  const handleRevoke = async (proof: PasswordProof): Promise<ProblemDetails | null> => {
    const refusal = await revoke(proof);
    if (refusal === null) {
      toastNotifier.success(t("secret.revoke.done"));
      focusHeading();
    }
    return refusal;
  };

  const handleMinted = (value: MintedRecoverySecret): void => {
    setMintProblem(null);
    setMinted(value);
    applyMinted(value);
    focusHeading();
  };

  // A 409 means the account already holds a secret and this surface's read is simply behind —
  // re-reading swaps the mint form for the revoke-then-mint view the API is describing, so the
  // user is not left pressing a button that can never succeed.
  const handleMintProblem = (value: ProblemDetails): void => {
    setMintProblem(value);
    if (value.type === RECOVERY_SECRET_ALREADY_EXISTS) reload();
  };

  const renderCurrent = (current: RecoverySecretStatus): ReactNode => {
    if (minted) {
      return (
        <MintedSecretNotice
          minted={minted}
          onAcknowledge={() => {
            setMinted(null);
            focusHeading();
          }}
        />
      );
    }
    if (current.exists) {
      return (
        <ExistingSecret
          live={current.live}
          mintedAt={current.mintedAt}
          expiresAt={current.expiresAt}
          revoking={revoking}
          onRevoke={handleRevoke}
        />
      );
    }
    return (
      <div className="recovery-secret__empty flex flex-col gap-3">
        <p className="text-foreground text-sm leading-relaxed" data-testid="recovery-secret__empty">
          {t("secret.none")}
        </p>
        <MintRecoverySecretForm onMinted={handleMinted} onProblem={handleMintProblem} />
      </div>
    );
  };

  return (
    <section
      className="recovery-secret flex flex-col gap-3"
      aria-labelledby="recovery-secret__title"
      data-testid="recovery-secret"
    >
      <h2
        id="recovery-secret__title"
        ref={headingRef}
        tabIndex={-1}
        className="text-foreground flex items-center gap-2 text-lg font-semibold outline-none"
        data-testid="recovery-secret__title"
      >
        <LifeBuoy className="size-4" aria-hidden="true" />
        {t("secret.title")}
      </h2>
      <p className="text-muted-foreground max-w-2xl text-sm leading-relaxed">
        {t("secret.purpose")}
      </p>

      {mintProblem?.type === RECOVERY_SECRET_ALREADY_EXISTS ? (
        <p
          className="text-foreground text-sm leading-relaxed"
          data-testid="recovery-secret__already-exists"
        >
          {t("secret.exists")}
        </p>
      ) : null}
      {mintProblem ? (
        <MutationError
          problem={mintProblem}
          words={unknownOutcomeWords(mintProblem, {
            title: t("secret.unknown"),
            detail: t("secret.unknownDetail"),
          })}
          onDismiss={() => setMintProblem(null)}
          testId="recovery-secret__mint-error"
        />
      ) : null}

      {revokeProblem ? (
        <MutationError
          problem={revokeProblem}
          words={unknownOutcomeWords(revokeProblem, {
            title: t("secret.revoke.unknown"),
            detail: t("secret.revoke.unknownDetail"),
          })}
          onDismiss={dismissRevokeProblem}
          testId="recovery-secret__revoke-error"
        />
      ) : null}

      <AsyncBoundary
        state={state}
        data={status ?? undefined}
        error={problem ?? undefined}
        errorAction={
          <Button
            type="button"
            variant="outline"
            size="sm"
            onClick={() => {
              focusHeading();
              reload();
            }}
            aria-label={t("secret.retryHint")}
            title={t("secret.retryHint")}
            data-testid="recovery-secret__retry"
          >
            {t("secret.retry")}
          </Button>
        }
      >
        {renderCurrent}
      </AsyncBoundary>
    </section>
  );
}

/**
 * The one and only reveal. The secret is selectable text beside a copy control rather than a
 * link or a download, so nothing about it ever reaches a URL, and the warning sits above it
 * rather than below: it has to be read before the value is acted on, not after.
 *
 * Exported for the back-office enrolment step, which reveals the secret it has just minted the
 * same way; the panel and that step never render together.
 */
export function MintedSecretNotice({
  minted,
  onAcknowledge,
}: Readonly<{ minted: MintedRecoverySecret; onAcknowledge: () => void }>) {
  const t = useTranslations("profile");
  // Shown once: leaving the page loses it.
  useUnsavedWork(true);
  return (
    <div
      className="recovery-secret__minted border-border bg-card space-y-3 rounded-lg border p-4"
      data-testid="recovery-secret__minted"
    >
      <output className="recovery-secret__minted-title text-foreground flex items-center gap-2 text-sm font-medium">
        <span
          className="recovery-secret__minted-dot bg-success size-2 shrink-0 rounded-full"
          aria-hidden="true"
        />
        {t("secret.minted.once")}
      </output>

      <ConcealedSecret testId="recovery-secret__show">
        <div className="recovery-secret__value-row flex flex-wrap items-center gap-2">
          <code
            className="recovery-secret__value border-border bg-muted text-foreground min-w-0 flex-1 rounded-md border px-2 py-1.5 font-mono text-xs break-all select-all"
            data-testid="recovery-secret__value"
          >
            {minted.secret}
          </code>
          <CopyButton
            value={minted.secret}
            label={t("secret.minted.copy")}
            copiedLabel={t("secret.minted.copied")}
            title={t("secret.minted.copyHint")}
            testId="recovery-secret__copy"
          />
        </div>
      </ConcealedSecret>

      <p className="text-muted-foreground text-sm leading-relaxed">{t("secret.minted.keep")}</p>

      <SecretInstants mintedAt={minted.mintedAt} expiresAt={minted.expiresAt} />

      <Button
        type="button"
        variant="outline"
        size="sm"
        onClick={onAcknowledge}
        aria-label={t("secret.minted.savedLabel")}
        title={t("secret.minted.savedHint")}
        data-testid="recovery-secret__acknowledge"
      >
        {t("secret.minted.saved")}
      </Button>
    </div>
  );
}

/**
 * The account holds a secret: what is known about it, and the only action left — destroying it.
 *
 * **The badge is the server's verdict, not a fixed label and not a clock reading.** Expiry does
 * not delete the row and no sweep does either, so a lapsed secret is still what the read returns
 * and still what blocks a second mint. Labelling it `Active` unconditionally tells the one person
 * who depends on this channel that they hold a way back in when they hold nothing; deciding it
 * here from `expiresAt` against this device's clock would be a second rule beside the one the
 * redemption applies. `live` is that one rule, as the server judged it at the read.
 */
function ExistingSecret({
  live,
  mintedAt,
  expiresAt,
  revoking,
  onRevoke,
}: Readonly<{
  live: boolean;
  mintedAt: string;
  expiresAt: string;
  revoking: boolean;
  onRevoke: (proof: PasswordProof) => Promise<ProblemDetails | null>;
}>) {
  const t = useTranslations("profile");
  return (
    <div
      className="recovery-secret__existing border-border bg-card space-y-3 rounded-lg border p-4"
      data-testid="recovery-secret__existing"
    >
      <StatusBadge
        variant={live ? "success" : "danger"}
        label={live ? t("secret.state.live") : t("secret.state.expired")}
        testId="recovery-secret__state"
      />
      <SecretInstants mintedAt={mintedAt} expiresAt={expiresAt} />
      <p className="text-muted-foreground text-sm leading-relaxed">
        {live ? t("secret.live") : t("secret.expired")}
      </p>
      <RevokeRecoverySecretDialog revoking={revoking} onRevoke={onRevoke} />
    </div>
  );
}

/**
 * Both instants, always together. The expiry is not decoration: this secret outlives most of
 * the passwords around it, and its expiry is the one way the channel closes with nobody acting,
 * so a holder who was never shown the date cannot plan around it.
 */
function SecretInstants({
  mintedAt,
  expiresAt,
}: Readonly<{ mintedAt: string; expiresAt: string }>) {
  const t = useTranslations("profile");
  const dates = useDateTimeProvider();
  return (
    <dl className="recovery-secret__instants grid grid-cols-1 gap-3 text-sm sm:grid-cols-2">
      <div className="recovery-secret__instant">
        <dt className="text-muted-foreground text-xs font-medium tracking-wide uppercase">
          {t("secret.createdAt")}
        </dt>
        <dd className="text-foreground mt-1" data-testid="recovery-secret__minted-at">
          {dates.formatIsoToLocalDateTime(mintedAt)}
        </dd>
      </div>
      <div className="recovery-secret__instant">
        <dt className="text-muted-foreground text-xs font-medium tracking-wide uppercase">
          {t("secret.expiresAt")}
        </dt>
        <dd className="text-foreground mt-1" data-testid="recovery-secret__expires-at">
          {dates.formatIsoToLocalDateTime(expiresAt)}
        </dd>
      </div>
    </dl>
  );
}

/**
 * Revoking destroys the account's only recovery edge, and nothing about the surface it sits on
 * warns of that, so the confirmation carries the consequence rather than the verb. The current
 * password is the proof it asks for: a session on its own may create no way back into this
 * account and may destroy none either, so a stolen one cannot close the last door behind it.
 *
 * The typed credential lives in this dialog's form state and nowhere else. Every exit resets
 * it — cancel, Esc, a dismissed overlay, and the submit itself — so a reopened dialog starts
 * empty whether the last attempt succeeded or was refused.
 *
 * A failed revoke closes the dialog and leaves the failure on the panel's persistent banner,
 * where a mutation failure belongs; the field only ever carries what this form itself refuses
 * to send. Closing also empties the code field, so a code that reached the server is never
 * resent; a refusal for the code tells the session the account holds a factor, so the dialog
 * asks for one from its next opening.
 */
function RevokeRecoverySecretDialog({
  revoking,
  onRevoke,
}: Readonly<{
  revoking: boolean;
  onRevoke: (proof: PasswordProof) => Promise<ProblemDetails | null>;
}>) {
  const t = useTranslations("profile");
  const fieldError = useFieldError();
  const [open, setOpen] = useState(false);
  const { asksForCode, demandCode } = useSecondFactorProof();

  const {
    register,
    handleSubmit,
    reset,
    setError,
    formState: { errors, isSubmitting },
  } = useZodForm<RevokeRecoverySecretFormValues>(RevokeRecoverySecretSchema, {
    defaultValues: { currentPassword: "", code: "" },
    losesNothing: true,
  });

  // `revoking` is the owner's flag and it is raised only once the async resolver has settled
  // and the port has been reached; two Enter presses inside that window both arrive, and each
  // spends a unit of the per-identity credential-proof budget that is the only ceiling on
  // guessing this password. `isSubmitting` covers the window `revoking` cannot see.
  const busy = isSubmitting || revoking;

  const close = (): void => {
    setOpen(false);
    reset();
  };

  const onSubmit = handleSubmit(async ({ currentPassword, code }) => {
    if (asksForCode && !code?.trim()) {
      setError(
        "code",
        { type: "required", message: SECOND_FACTOR_CODE_REQUIRED_MESSAGE },
        { shouldFocus: true },
      );
      return;
    }
    const refusal = await onRevoke(asksForCode ? { currentPassword, code } : { currentPassword });
    if (refusal !== null && isInvalidSecondFactorCode(refusal)) demandCode();
    close();
  });

  return (
    <Dialog
      open={open}
      onOpenChange={(next: boolean) => {
        // Dismissing mid-flight would hide whether the secret still works, so the dialog holds until the answer.
        if (next) setOpen(true);
        else if (!busy) close();
      }}
    >
      <DialogTrigger
        render={
          <Button
            type="button"
            variant="destructive"
            size="sm"
            aria-label={t("secret.revoke.name")}
            title={t("secret.revoke.name")}
            data-testid="recovery-secret__revoke"
          >
            {t("secret.revoke.action")}
          </Button>
        }
      />
      <DialogContent className="sm:max-w-md" data-testid="recovery-secret__revoke-dialog">
        {/* The dialog mounts only after a click, so no unhydrated form can exist here to
            perform a native GET carrying the password in the URL. */}
        <form onSubmit={onSubmit} className="flex flex-col gap-4" noValidate>
          <DialogHeader>
            <div className="flex items-start gap-3">
              <span
                className="bg-destructive/10 text-destructive flex size-10 shrink-0 items-center justify-center rounded-full"
                aria-hidden="true"
              >
                <TriangleAlert className="size-5" />
              </span>
              <div className="flex min-w-0 flex-1 flex-col gap-2">
                <DialogTitle className="text-lg">{t("secret.revoke.name")}</DialogTitle>
                <DialogDescription className="text-base leading-relaxed">
                  {t("secret.revoke.consequence")}
                </DialogDescription>
              </div>
            </div>
          </DialogHeader>

          <FormField
            name="currentPassword"
            label={t("password.current")}
            required
            error={fieldError(errors.currentPassword)}
            helper={t("secret.revoke.passwordHint")}
          >
            <PasswordInput
              autoComplete="current-password"
              defaultRevealed={false}
              toggleTestId="recovery-secret__revoke-password-toggle"
              {...register("currentPassword")}
              data-testid="recovery-secret__revoke-password"
            />
          </FormField>

          {asksForCode ? (
            <SecondFactorCodeField
              error={fieldError(errors.code)}
              testId="recovery-secret__revoke-code"
              {...register("code")}
            />
          ) : null}

          <DialogFooter>
            <DialogClose
              render={
                <Button
                  type="button"
                  variant="ghost"
                  disabled={busy}
                  aria-label={t("secret.revoke.cancelLabel")}
                  title={t("secret.revoke.cancelLabel")}
                >
                  {t("secret.revoke.cancel")}
                </Button>
              }
            />
            <Button
              type="submit"
              variant="destructive"
              disabled={busy}
              data-icon={busy ? "inline-start" : undefined}
              aria-label={t("secret.revoke.confirm")}
              title={t("secret.revoke.confirm")}
              data-testid="recovery-secret__revoke-confirm"
            >
              {busy ? (
                <>
                  <Spinner className="size-4" testId="recovery-secret__revoke-spinner" />
                  {t("secret.revoke.revoking")}
                </>
              ) : (
                t("secret.revoke.confirm")
              )}
            </Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
  );
}
