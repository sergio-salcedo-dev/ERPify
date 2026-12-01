"use client";

import { type FormEvent, useEffect, useRef, useState } from "react";
import { ShieldCheck } from "lucide-react";
import { CopyButton, MutationError, Spinner, StatusBadge } from "@/components/erpify";
import { Button } from "@/components/ui/button";
import { container } from "@/context/shared/dependency-injection/infrastructure/Container";
import { HttpError } from "@/context/shared/http-client/domain/HttpError";
import type { ProblemDetails } from "@/context/shared/error/domain/ProblemDetails";
import { toastNotifier } from "@/context/shared/notification/infrastructure/Toast";
import { useSession } from "@/context/shared/access/application/useSession";
import type { PasswordProof } from "@/context/shared/access/domain/PasswordProof";
import {
  SecondFactorActivationUnreadable,
  SecondFactorProblemType,
  type TotpEnrolment,
} from "@/context/shared/access/domain/SecondFactor";
import { holdCredentialReplacementReload } from "@/context/shared/navigation/infrastructure/credentialReplacement";
import {
  SECOND_FACTOR_REPOSITORY_KEY,
  type SecondFactorRepository,
} from "@/context/shared/access/domain/SecondFactorRepository";
import { SecondFactorCodeField } from "@/context/shared/access/infrastructure/ui/SecondFactorCodeField";
import { useZodForm } from "@/context/shared/validation/infrastructure";
import {
  SecondStepCodeSchema,
  type SecondStepCodeFormValues,
} from "@/context/backoffice/user/application/schemas/auth/secondFactorCode";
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

const PROOF_DIALOG: Record<
  ProofAct,
  {
    title: string;
    description: string;
    confirmLabel: string;
    helper: string;
    tone: "default" | "destructive";
  }
> = {
  [ProofAct.ENROL]: {
    title: "Set up two-step verification",
    description:
      "Enter your password to start. You will then add this account to an authenticator app and confirm it with a code.",
    confirmLabel: "Continue",
    helper:
      "Setting up a second factor asks for your password, so a borrowed session cannot add one.",
    tone: "default",
  },
  [ProofAct.REGENERATE]: {
    title: "Generate new recovery codes",
    description:
      "Your current recovery codes stop working the moment the new ones are issued. Keep the new ones somewhere safe.",
    confirmLabel: "Generate codes",
    helper:
      "Issuing recovery codes asks for your password and a code, so a borrowed session cannot read them.",
    tone: "default",
  },
  [ProofAct.DISABLE]: {
    title: "Turn off two-step verification",
    description:
      "Your password alone will sign you in again, and your recovery codes stop working. You can turn it back on at any time.",
    confirmLabel: "Turn off",
    helper:
      "Turning it off asks for your password and a code, so a borrowed session cannot remove it.",
    tone: "destructive",
  },
};

const CODES_SHOWN_ONCE =
  "Save your recovery codes now — this is the only time they are shown. Each one signs you in once if you lose your authenticator.";

const ACTIVATION_UNREADABLE =
  "Two-step verification is very likely on now, but its recovery codes could not be shown. Issue new recovery codes now, so you are not left without a way back in.";

const ENROLMENT_CLOSED =
  "That setup is no longer open: it closes ten minutes after it starts or after five wrong codes. Start again to get a new secret.";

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
  // Where focus goes when what held it is gone: the dialog's trigger after an act that replaced it, the codes'
  // acknowledgement once the codes are hidden.
  const headingRef = useRef<HTMLHeadingElement>(null);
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
        toastNotifier.success("New recovery codes issued");
      } else if (act === ProofAct.DISABLE) {
        await secondFactors().disable(proof);
        markEnabled(false);
        setRecoveryCodes(null);
        toastNotifier.success("Two-step verification turned off");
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

  const handleEnabled = (codes: readonly string[]): void => {
    setEnrolment(null);
    clearNotices();
    setRecoveryCodes(codes);
    markEnabled(true);
    toastNotifier.success("Two-step verification is on");
  };

  const handleActivationUnreadable = (): void => {
    setEnrolment(null);
    setProblem(null);
    setActivationUnreadable(true);
    markEnabled(true);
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
          onAcknowledge={() => {
            setRecoveryCodes(null);
            headingRef.current?.focus();
          }}
        />
      );
    }
    if (enrolment) {
      return (
        <EnrolmentStep
          enrolment={enrolment}
          onEnabled={handleEnabled}
          onUnreadable={handleActivationUnreadable}
          onProblem={handleEnrolmentProblem}
          onCancel={() => setEnrolment(null)}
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
            aria-label="Generate new recovery codes"
            title="Generate new recovery codes"
            data-testid="second-factor__regenerate"
          >
            New recovery codes
          </Button>
          <Button
            type="button"
            variant="destructive"
            size="sm"
            onClick={() => open(ProofAct.DISABLE)}
            aria-label="Turn off two-step verification"
            title="Turn off two-step verification"
            data-testid="second-factor__disable"
          >
            Turn off
          </Button>
        </div>
      );
    }
    return (
      <div className="second-factor__off flex flex-col gap-3">
        <p className="text-foreground text-sm leading-relaxed" data-testid="second-factor__off">
          Signing in asks for your password only. Turn on two-step verification so that a stolen
          password is not enough to get into this account.
        </p>
        <div>
          <Button
            type="button"
            size="sm"
            onClick={() => open(ProofAct.ENROL)}
            aria-label="Set up two-step verification"
            title="Set up two-step verification"
            data-testid="second-factor__enable"
          >
            Set up
          </Button>
        </div>
      </div>
    );
  };

  const dialog = PROOF_DIALOG[act ?? shownAct];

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
        Two-step verification
      </h2>
      <p className="text-muted-foreground max-w-2xl text-sm leading-relaxed">
        A code from an authenticator app on your phone, asked for after your password every time you
        sign in and whenever you change a credential or an administrator&apos;s authority.
      </p>
      <div>
        <StatusBadge
          variant={enabled ? "success" : "neutral"}
          label={enabled ? "On" : "Off"}
          testId="second-factor__state"
        />
      </div>

      {activationUnreadable ? (
        <p
          role="alert"
          className="text-warning-strong text-sm leading-relaxed"
          data-testid="second-factor__activation-unreadable"
        >
          {ACTIVATION_UNREADABLE}
        </p>
      ) : null}
      {enrolmentClosed ? (
        <p
          className="text-foreground text-sm leading-relaxed"
          data-testid="second-factor__enrolment-closed"
        >
          {ENROLMENT_CLOSED}
        </p>
      ) : null}
      {problem ? (
        <MutationError
          problem={problem}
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
  onEnabled,
  onUnreadable,
  onProblem,
  onCancel,
}: Readonly<{
  enrolment: TotpEnrolment;
  onEnabled: (recoveryCodes: readonly string[]) => void;
  onUnreadable: () => void;
  onProblem: (problem: ProblemDetails) => void;
  onCancel: () => void;
}>) {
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
    try {
      const enabled = await secondFactors().confirm(code);
      onEnabled(enabled.recoveryCodes);
    } catch (error) {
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
        setError(
          "code",
          { type: "server", message: error.problem.detail ?? error.problem.title },
          { shouldFocus: true },
        );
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
        <li>Open your authenticator app and add an account.</li>
        <li>Type the setup key below, or paste the setup link if your app accepts one.</li>
        <li>Enter the 6-digit code the app shows to turn two-step verification on.</li>
      </ol>

      <SecretRow
        label="Setup key"
        value={enrolment.secret}
        copyLabel="Copy key"
        copiedLabel="Key copied"
        copyTitle="Copy the setup key to the clipboard"
        testId="second-factor__secret"
      />
      <SecretRow
        label="Setup link"
        value={enrolment.provisioningUri}
        copyLabel="Copy link"
        copiedLabel="Link copied"
        copyTitle="Copy the setup link to the clipboard"
        testId="second-factor__uri"
      />
      <p className="text-muted-foreground text-sm leading-relaxed">
        Both are the secret your app uses to make codes: keep them to yourself. They are shown only
        while you set up, and this setup closes after ten minutes.
      </p>

      <form
        onSubmit={onSubmit}
        className="space-y-4"
        noValidate
        data-testid="second-factor__confirm-form"
      >
        <SecondFactorCodeField
          label="Code from your authenticator app"
          helper="The 6-digit code your app shows for this account."
          error={errors.code?.message}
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
            aria-label="Cancel the setup"
            title="Cancel the setup"
            data-testid="second-factor__cancel-enrolment"
          >
            Cancel
          </Button>
          <Button
            type="submit"
            size="sm"
            disabled={isSubmitting}
            data-icon={isSubmitting ? "inline-start" : undefined}
            aria-label="Turn on two-step verification"
            title="Turn on two-step verification"
            data-testid="second-factor__confirm-submit"
          >
            {isSubmitting ? (
              <>
                <Spinner className="size-3.5" testId="second-factor__confirm-spinner" />
                Turning on…
              </>
            ) : (
              "Turn on"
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
  onAcknowledge,
}: Readonly<{ codes: readonly string[]; onAcknowledge: () => void }>) {
  // While the codes are on screen nothing may discard them unasked: the activation that issued them replaced the
  // session cookie, so a request still in flight with the old one would otherwise reload the page under the new
  // one — held until they are acknowledged — and leaving the page asks first.
  useEffect(() => {
    const release = holdCredentialReplacementReload();
    const warn = (event: BeforeUnloadEvent): void => {
      event.preventDefault();
    };
    globalThis.addEventListener("beforeunload", warn);
    return () => {
      globalThis.removeEventListener("beforeunload", warn);
      release();
    };
  }, []);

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
        {CODES_SHOWN_ONCE}
      </output>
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
      <div className="flex flex-wrap gap-2">
        <CopyButton
          value={codes.join("\n")}
          label="Copy codes"
          copiedLabel="Codes copied"
          title="Copy every recovery code to the clipboard"
          testId="second-factor__codes-copy"
        />
        <Button
          type="button"
          variant="outline"
          size="sm"
          onClick={onAcknowledge}
          aria-label="I have saved my recovery codes"
          title="Hide the recovery codes"
          data-testid="second-factor__codes-acknowledge"
        >
          I have saved them
        </Button>
      </div>
      <p className="text-muted-foreground text-sm leading-relaxed">
        Keep them in a password manager, or on paper somewhere only you can reach. Only their
        fingerprints are stored, so nobody can show them to you again.
      </p>
    </div>
  );
}
