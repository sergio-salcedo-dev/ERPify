"use client";

import { type FormEvent, useCallback, useEffect, useRef, useState } from "react";
import Link from "next/link";
import { useTranslations } from "next-intl";
import { ShieldCheck } from "lucide-react";
import {
  CopyButton,
  MutationError,
  unknownOutcomeWords,
  Spinner,
  StatusBadge,
  serverFieldError,
} from "@/components/erpify";
import { Button } from "@/components/ui/button";
import { noteSessionGone } from "@/context/shared/navigation/application/heldMove";
import { useUnsavedWork } from "@/context/shared/navigation/application/useUnsavedWork";
import {
  currentDeparture,
  DepartureReason,
} from "@/context/shared/navigation/application/departure";
import { container } from "@/context/shared/dependency-injection/infrastructure/Container";
import { HttpError } from "@/context/shared/http-client/domain/HttpError";
import type { ProblemDetails } from "@/context/shared/error/domain/ProblemDetails";
import { safeHref } from "@/context/shared/navigation/domain/safeHref";
import { Routes } from "@/context/shared/routing/domain/Routes";
import { toastNotifier } from "@/context/shared/notification/infrastructure/Toast";
import { useSession } from "@/context/shared/access/application/useSession";
import type { PasswordProof } from "@/context/shared/access/domain/PasswordProof";
import {
  SecondFactorActivationUnreadable,
  SecondFactorProblemType,
  type EnabledSecondFactor,
  type TotpEnrolment,
} from "@/context/shared/access/domain/SecondFactor";
import {
  recoveryCodesIssued,
  recoveryCodesRead,
} from "@/context/shared/access/application/unreadRecoveryCodes";
import { holdCredentialReplacementReload } from "@/context/shared/navigation/infrastructure/credentialReplacement";
import {
  SECOND_FACTOR_REPOSITORY_KEY,
  type SecondFactorRepository,
} from "@/context/shared/access/domain/SecondFactorRepository";
import { SecondFactorCodeField } from "@/context/shared/access/infrastructure/ui/SecondFactorCodeField";
import { useFieldError } from "@/context/backoffice/user/infrastructure/ui/useFieldError";
import { useZodForm } from "@/context/shared/validation/infrastructure";
import {
  SecondStepCodeSchema,
  type SecondStepCodeFormValues,
} from "@/context/backoffice/user/application/schemas/auth/secondFactorCode";
import { ConcealedSecret } from "@/app/backoffice/_components/ConcealedSecret";
import {
  CurrentPasswordDialog,
  isRefusedPasswordProof,
} from "@/app/backoffice/_components/CurrentPasswordDialog";

/** The three acts behind the password; each opens the same proof dialog with its own words. */
const ProofAct = {
  ENROL: "enrol",
  REGENERATE: "regenerate",
  DISABLE: "disable",
} as const;
type ProofAct = (typeof ProofAct)[keyof typeof ProofAct];

/** The words of the proof dialog for one act. */
function useProofDialog(act: ProofAct): Readonly<{
  title: string;
  description: string;
  confirmLabel: string;
  helper: string;
  tone: "default" | "destructive";
}> {
  const t = useTranslations("profile");
  switch (act) {
    case ProofAct.ENROL:
      return {
        title: t("factor.enrol.title"),
        description: t("factor.enrol.body"),
        confirmLabel: t("factor.enrol.confirm"),
        helper: t("factor.enrol.passwordHint"),
        tone: "default",
      };
    case ProofAct.REGENERATE:
      return {
        title: t("factor.renew.title"),
        description: t("factor.renew.body"),
        confirmLabel: t("factor.renew.confirm"),
        helper: t("factor.renew.passwordHint"),
        tone: "default",
      };
    case ProofAct.DISABLE:
      return {
        title: t("factor.disable.title"),
        description: t("factor.disable.body"),
        confirmLabel: t("factor.disable.action"),
        helper: t("factor.disable.passwordHint"),
        tone: "destructive",
      };
  }
}

function secondFactors(): SecondFactorRepository {
  return container.get<SecondFactorRepository>(SECOND_FACTOR_REPOSITORY_KEY);
}

/**
 * The signed-in account's optional second factor: whether it is on, and the acts that change that — setting it up,
 * issuing new recovery codes, turning it off. Each act re-proves the password (and, once a factor is on, its code)
 * through the shared proof dialog, so a refused proof stays on its field and every other failure lands on this
 * panel's persistent banner.
 *
 * Two credentials pass through this panel and live in its state only for as long as they are shown: the
 * authenticator's secret, during the setup, and the recovery codes, until the user says they are saved. Leaving the
 * page discards both; nothing reaches storage, a URL or a link. The secret is shown as text for typing by hand and as
 * the `otpauth://` URI an authenticator imports — no QR code is drawn, because the tree holds no QR encoder and the
 * secret is not handed to a third-party service to draw one.
 *
 * Whether a factor is on is read from the session (`/me`) and corrected there by every act that changes it, so the
 * other re-proving forms ask for a code from then on.
 */
export function SecondFactorPanel() {
  const t = useTranslations("profile");
  const { session, override } = useSession();
  const enabled = session?.user.secondFactorEnabled === true;
  const [act, setAct] = useState<ProofAct | null>(null);
  // The dialog keeps its words through the close animation, after `act` is cleared.
  const [shownAct, setShownAct] = useState<ProofAct>(ProofAct.ENROL);
  const [problem, setProblem] = useState<ProblemDetails | null>(null);
  const [enrolment, setEnrolment] = useState<TotpEnrolment | null>(null);
  const [recoveryCodes, setRecoveryCodes] = useState<readonly string[] | null>(null);
  // Only the confirmation's own 409 means the setup closed; the same type elsewhere means no factor is on.
  const [enrolmentClosed, setEnrolmentClosed] = useState(false);
  const [activationUnreadable, setActivationUnreadable] = useState(false);
  // The organization suspended the person while they enrolled: this device holds no session any more.
  const [signedOut, setSignedOut] = useState(false);
  // Where focus goes when what held it is gone: the dialog's trigger after an act that replaced it, the setup once it
  // is left or finished, the codes' acknowledgement once the codes are hidden.
  const headingRef = useRef<HTMLHeadingElement>(null);
  const focusHeading = (): void => headingRef.current?.focus();
  // Held from the moment a code is sent, so that a request refused meanwhile cannot take the page away before the codes
  // it brings are on it; from there on they hold it themselves.
  const releaseConfirmation = useRef<(() => void) | null>(null);
  const endConfirmation = useCallback((): void => {
    releaseConfirmation.current?.();
    releaseConfirmation.current = null;
  }, []);
  const holdForConfirmation = (): void => {
    endConfirmation();
    releaseConfirmation.current = holdCredentialReplacementReload();
  };
  const isMounted = useRef(false);
  useEffect(() => {
    isMounted.current = true;
    return () => {
      isMounted.current = false;
      endConfirmation();
    };
  }, [endConfirmation]);

  // An act that succeeded replaced the button that opened its dialog, so the focus cannot go back to it.
  const actSucceeded = useRef(false);

  const open = (next: ProofAct): void => {
    actSucceeded.current = false;
    setShownAct(next);
    setAct(next);
  };

  const clearNotices = (): void => {
    setProblem(null);
    setEnrolmentClosed(false);
    setActivationUnreadable(false);
  };

  const markEnabled = (value: boolean): void => override({ user: { secondFactorEnabled: value } });

  // A conflict means this surface's picture of the factor is behind the server's: correct it so the panel offers the
  // act that can succeed, and keep the problem on the banner so the user reads why.
  const handleConflict = (details: ProblemDetails): void => {
    if (details.type === SecondFactorProblemType.ALREADY_ENABLED) markEnabled(true);
    if (details.type === SecondFactorProblemType.NOT_ENROLLED && act !== ProofAct.ENROL) {
      markEnabled(false);
    }
  };

  const confirmProof = async (proof: PasswordProof): Promise<void> => {
    try {
      if (act === ProofAct.ENROL) {
        setEnrolment(await secondFactors().enrol(proof));
      } else if (act === ProofAct.REGENERATE) {
        setRecoveryCodes(await secondFactors().regenerateRecoveryCodes(proof));
        setActivationUnreadable(false);
        toastNotifier.success(t("factor.renew.done"));
      } else if (act === ProofAct.DISABLE) {
        await secondFactors().disable(proof);
        markEnabled(false);
        setRecoveryCodes(null);
        toastNotifier.success(t("factor.disable.done"));
      }
      setProblem(null);
      setEnrolmentClosed(false);
      actSucceeded.current = true;
    } catch (error) {
      if (!(error instanceof HttpError) || isRefusedPasswordProof(error)) throw error;
      handleConflict(error.problem);
      setProblem(error.problem);
    }
  };

  const handleEnabled = ({ recoveryCodes: codes, accessSuspended }: EnabledSecondFactor): void => {
    // Whoever left the page meanwhile will not see them, and nothing waits for them any more.
    if (!isMounted.current) recoveryCodesRead();
    setEnrolment(null);
    clearNotices();
    setSignedOut(accessSuspended);
    if (accessSuspended) noteSessionGone();
    setRecoveryCodes(codes);
    markEnabled(true);
    focusHeading();
    toastNotifier.success(t("factor.enrol.done"));
  };

  const handleActivationUnreadable = (): void => {
    setEnrolment(null);
    setProblem(null);
    setActivationUnreadable(true);
    markEnabled(true);
    focusHeading();
  };

  const handleEnrolmentProblem = (details: ProblemDetails): void => {
    if (details.type === SecondFactorProblemType.NOT_ENROLLED) {
      setEnrolment(null);
      setEnrolmentClosed(true);
      setProblem(details);
      return;
    }
    if (details.type === SecondFactorProblemType.ALREADY_ENABLED) {
      setEnrolment(null);
      markEnabled(true);
    }
    setProblem(details);
  };

  const renderBody = () => {
    if (recoveryCodes) {
      return (
        <RecoveryCodesNotice
          codes={recoveryCodes}
          onShown={endConfirmation}
          onAcknowledge={() => {
            setRecoveryCodes(null);
            focusHeading();
          }}
        />
      );
    }
    if (signedOut) return null;
    if (enrolment) {
      return (
        <EnrolmentStep
          enrolment={enrolment}
          onSent={holdForConfirmation}
          onEnabled={handleEnabled}
          onFailed={endConfirmation}
          onUnreadable={handleActivationUnreadable}
          onProblem={handleEnrolmentProblem}
          onCancel={() => {
            setEnrolment(null);
            focusHeading();
          }}
        />
      );
    }
    if (enabled) {
      return (
        <div className="second-factor__actions flex flex-wrap gap-2">
          <Button
            type="button"
            variant="outline"
            size="sm"
            onClick={() => open(ProofAct.REGENERATE)}
            aria-label={t("factor.renew.title")}
            title={t("factor.renew.title")}
            data-testid="second-factor__regenerate"
          >
            {t("factor.renew.action")}
          </Button>
          <Button
            type="button"
            variant="destructive"
            size="sm"
            onClick={() => open(ProofAct.DISABLE)}
            aria-label={t("factor.disable.title")}
            title={t("factor.disable.title")}
            data-testid="second-factor__disable"
          >
            {t("factor.disable.action")}
          </Button>
        </div>
      );
    }
    return (
      <div className="second-factor__off flex flex-col gap-3">
        <p className="text-foreground text-sm leading-relaxed" data-testid="second-factor__off">
          {t("factor.invite")}
        </p>
        <div>
          <Button
            type="button"
            size="sm"
            onClick={() => open(ProofAct.ENROL)}
            aria-label={t("factor.enrol.title")}
            title={t("factor.enrol.title")}
            data-testid="second-factor__enable"
          >
            {t("factor.enrol.action")}
          </Button>
        </div>
      </div>
    );
  };

  const dialog = useProofDialog(act ?? shownAct);

  return (
    <section
      className="second-factor flex flex-col gap-3"
      aria-labelledby="second-factor__title"
      data-testid="second-factor"
    >
      <h2
        id="second-factor__title"
        ref={headingRef}
        tabIndex={-1}
        className="text-foreground flex items-center gap-2 text-lg font-semibold outline-none"
        data-testid="second-factor__title"
      >
        <ShieldCheck className="size-4" aria-hidden="true" />
        {t("factor.title")}
      </h2>
      <p className="text-muted-foreground max-w-2xl text-sm leading-relaxed">
        {t("factor.purpose")}
      </p>
      <div>
        <StatusBadge
          variant={enabled ? "success" : "neutral"}
          label={enabled ? t("factor.on") : t("factor.off")}
          testId="second-factor__state"
        />
      </div>

      {activationUnreadable ? (
        <p
          role="alert"
          className="text-warning-strong text-sm leading-relaxed"
          data-testid="second-factor__activation-unreadable"
        >
          {t("factor.unreadable")}
        </p>
      ) : null}
      {signedOut ? (
        <div
          className="second-factor__signed-out space-y-2"
          data-testid="second-factor__signed-out"
        >
          <p role="alert" className="text-warning-strong text-sm leading-relaxed">
            {t("factor.withoutAccess")}
          </p>
          <Link
            href={safeHref(Routes.LOGIN)}
            className="text-foreground text-sm font-medium underline underline-offset-4 inline-flex items-center any-pointer-coarse:min-h-11"
            aria-label={t("password.signIn")}
            title={t("password.signIn")}
            data-testid="second-factor__sign-in"
          >
            {t("password.signIn")}
          </Link>
        </div>
      ) : null}
      {enrolmentClosed ? (
        <p
          className="text-foreground text-sm leading-relaxed"
          data-testid="second-factor__enrolment-closed"
        >
          {t("factor.closed")}
        </p>
      ) : null}
      {problem ? (
        <MutationError
          problem={problem}
          words={unknownOutcomeWords(problem, {
            title: t("factor.unknown"),
            detail: t("factor.unknownDetail"),
          })}
          onDismiss={() => {
            setProblem(null);
            setEnrolmentClosed(false);
          }}
          testId="second-factor__error"
        />
      ) : null}

      {renderBody()}

      <CurrentPasswordDialog
        open={act !== null}
        onOpenChange={(open) => {
          if (!open) setAct(null);
        }}
        title={dialog.title}
        description={dialog.description}
        confirmLabel={dialog.confirmLabel}
        tone={dialog.tone}
        helper={dialog.helper}
        testIdPrefix={`second-factor__${act ?? shownAct}`}
        testIdSeparator="-"
        finalFocus={() => (actSucceeded.current ? headingRef.current : true)}
        onConfirm={confirmProof}
      />
    </section>
  );
}

/**
 * The setup's middle step: the secret to add to an authenticator, and the code that proves it was added. The factor
 * gates nothing until this code is accepted; the secret is in this component's props for as long as the step is on
 * screen and in no later response.
 */
function EnrolmentStep({
  enrolment,
  onSent,
  onEnabled,
  onFailed,
  onUnreadable,
  onProblem,
  onCancel,
}: Readonly<{
  enrolment: TotpEnrolment;
  onSent: () => void;
  onEnabled: (enabled: EnabledSecondFactor) => void;
  onFailed: () => void;
  onUnreadable: () => void;
  onProblem: (problem: ProblemDetails) => void;
  onCancel: () => void;
}>) {
  const t = useTranslations("profile");
  // The secret is shown in this step alone: leaving the page starts the setup again.
  useUnsavedWork(true);
  const fieldError = useFieldError();
  const [fatal, setFatal] = useState<unknown>(null);
  // In-flight latch: a second Enter would present the same code twice, and the replay is a refusal the pending
  // enrolment counts toward its five-code cap.
  const submitting = useRef(false);
  const {
    register,
    handleSubmit,
    setError,
    setValue,
    formState: { errors, isSubmitting },
  } = useZodForm<SecondStepCodeFormValues>(SecondStepCodeSchema, { defaultValues: { code: "" } });

  const confirm = handleSubmit(async ({ code }) => {
    onSent();
    try {
      onEnabled(await secondFactors().confirm(code));
    } catch (error) {
      onFailed();
      if (error instanceof SecondFactorActivationUnreadable) {
        onUnreadable();
        return;
      }
      // A code that reached the server is spent or counted: the next try needs a new one.
      setValue("code", "");
      if (!(error instanceof HttpError)) {
        setFatal(() => error);
        return;
      }
      if (error.problem.type === SecondFactorProblemType.INVALID_CODE) {
        setError("code", serverFieldError(error.problem), { shouldFocus: true });
        return;
      }
      onProblem(error.problem);
    }
  });

  const onSubmit = (event: FormEvent<HTMLFormElement>) => {
    if (submitting.current) {
      event.preventDefault();
      return;
    }
    submitting.current = true;
    return confirm(event).finally(() => {
      submitting.current = false;
    });
  };

  if (fatal !== null) throw fatal;

  return (
    <div
      className="second-factor__enrolment border-border bg-card space-y-4 rounded-lg border p-4"
      data-testid="second-factor__enrolment"
    >
      <ol className="text-foreground list-decimal space-y-1 pl-5 text-sm leading-relaxed">
        <li>{t("factor.setup.open")}</li>
        <li>{t("factor.setup.type")}</li>
        <li>{t("factor.setup.enter")}</li>
      </ol>

      <ConcealedSecret testId="second-factor__show-secret">
        <SecretRow
          label={t("factor.setup.key")}
          value={enrolment.secret}
          copyLabel={t("factor.setup.keyCopy")}
          copiedLabel={t("factor.setup.keyCopied")}
          copyTitle={t("factor.setup.keyHint")}
          testId="second-factor__secret"
        />
        <SecretRow
          label={t("factor.setup.link")}
          value={enrolment.provisioningUri}
          copyLabel={t("factor.setup.linkCopy")}
          copiedLabel={t("factor.setup.linkCopied")}
          copyTitle={t("factor.setup.linkHint")}
          testId="second-factor__uri"
        />
      </ConcealedSecret>
      <p className="text-muted-foreground text-sm leading-relaxed">{t("factor.setup.secrecy")}</p>

      <form
        onSubmit={onSubmit}
        className="space-y-4"
        noValidate
        data-testid="second-factor__confirm-form"
      >
        <SecondFactorCodeField
          label={t("factor.setup.code")}
          helper={t("factor.setup.codeHint")}
          error={fieldError(errors.code)}
          testId="second-factor__confirm-code"
          {...register("code")}
        />
        <div className="flex flex-col gap-2 sm:flex-row sm:justify-end">
          <Button
            type="button"
            variant="ghost"
            size="sm"
            disabled={isSubmitting}
            onClick={onCancel}
            aria-label={t("factor.setup.cancelLabel")}
            title={t("factor.setup.cancelLabel")}
            data-testid="second-factor__cancel-enrolment"
          >
            {t("factor.setup.cancel")}
          </Button>
          <Button
            type="submit"
            size="sm"
            disabled={isSubmitting}
            data-icon={isSubmitting ? "inline-start" : undefined}
            aria-label={t("factor.setup.confirmLabel")}
            title={t("factor.setup.confirmLabel")}
            data-testid="second-factor__confirm-submit"
          >
            {isSubmitting ? (
              <>
                <Spinner className="size-3.5" testId="second-factor__confirm-spinner" />
                {t("factor.setup.confirming")}
              </>
            ) : (
              t("factor.setup.confirm")
            )}
          </Button>
        </div>
      </form>
    </div>
  );
}

function SecretRow({
  label,
  value,
  copyLabel,
  copiedLabel,
  copyTitle,
  testId,
}: Readonly<{
  label: string;
  value: string;
  copyLabel: string;
  copiedLabel: string;
  copyTitle: string;
  testId: string;
}>) {
  return (
    <div className="second-factor__secret-row space-y-1">
      <p className="text-muted-foreground text-xs font-medium tracking-wide uppercase">{label}</p>
      <div className="flex flex-wrap items-center gap-2">
        <code
          className="border-border bg-muted text-foreground min-w-0 flex-1 rounded-md border px-2 py-1.5 font-mono text-xs break-all select-all"
          data-testid={testId}
        >
          {value}
        </code>
        <CopyButton
          value={value}
          label={copyLabel}
          copiedLabel={copiedLabel}
          title={copyTitle}
          testId={`${testId}-copy`}
        />
      </div>
    </div>
  );
}

/**
 * The one and only reveal of a set of recovery codes, after the setup or a new issue. The warning sits above them,
 * and one copy control takes the whole set, one code per line, so none is left behind.
 */
function RecoveryCodesNotice({
  codes,
  onShown,
  onAcknowledge,
}: Readonly<{ codes: readonly string[]; onShown: () => void; onAcknowledge: () => void }>) {
  const t = useTranslations("profile");
  useUnsavedWork(true);
  // While the codes are on screen nothing may discard them unasked: the activation that issued them replaced the
  // session cookie, so a request still in flight with the old one would otherwise reload the page under the new
  // one — held until they are acknowledged — a sign-out stops, and leaving the page asks first.
  useEffect(() => {
    const release = holdCredentialReplacementReload();
    recoveryCodesIssued();
    onShown();
    const warn = (event: BeforeUnloadEvent): void => {
      // Both were asked for knowing what would be lost, and the session has moved whether or not the page stays.
      const departure = currentDeparture();
      if (departure === DepartureReason.ORGANIZATION_SWITCH) return;
      if (departure === DepartureReason.SESSION_MOVED) return;
      event.preventDefault();
    };
    globalThis.addEventListener("beforeunload", warn);
    return () => {
      globalThis.removeEventListener("beforeunload", warn);
      recoveryCodesRead();
      release();
    };
  }, [onShown]);

  return (
    <div
      className="second-factor__codes border-border bg-card space-y-3 rounded-lg border p-4"
      data-testid="second-factor__codes"
    >
      <output className="second-factor__codes-title text-foreground flex items-center gap-2 text-sm font-medium">
        <span
          className="second-factor__codes-dot bg-success size-2 shrink-0 rounded-full"
          aria-hidden="true"
        />
        {t("factor.codes.once")}
      </output>
      <ConcealedSecret testId="second-factor__show-codes">
        <ol
          className="second-factor__codes-list grid grid-cols-1 gap-1 sm:grid-cols-2"
          data-testid="second-factor__codes-list"
        >
          {codes.map((code) => (
            <li key={code}>
              <code className="text-foreground font-mono text-sm select-all">{code}</code>
            </li>
          ))}
        </ol>
        <CopyButton
          value={codes.join("\n")}
          label={t("factor.codes.copy")}
          copiedLabel={t("factor.codes.copied")}
          title={t("factor.codes.copyHint")}
          testId="second-factor__codes-copy"
        />
      </ConcealedSecret>
      <div>
        <Button
          type="button"
          variant="outline"
          size="sm"
          onClick={onAcknowledge}
          aria-label={t("factor.codes.savedLabel")}
          title={t("factor.codes.savedHint")}
          data-testid="second-factor__codes-acknowledge"
        >
          {t("factor.codes.saved")}
        </Button>
      </div>
      <p className="text-muted-foreground text-sm leading-relaxed">{t("factor.codes.keep")}</p>
    </div>
  );
}
