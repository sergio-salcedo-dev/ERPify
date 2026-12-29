"use client";

import { type FormEvent, useEffect, useId, useRef, useState } from "react";
import Link from "next/link";
import { useSearchParams } from "next/navigation";
import { useTranslations } from "next-intl";
import { useZodForm } from "@/context/shared/validation/infrastructure";
import {
  ResetPasswordSchema,
  type ResetPasswordFormValues,
} from "@/context/backoffice/user/application/schemas/auth/ResetPasswordSchema";
import { container } from "@/context/shared/dependency-injection/infrastructure/Container";
import type { ResetPasswordRepository } from "@/context/backoffice/user/domain/ResetPasswordRepository";
import {
  ResetPasswordOutcomeKind,
  type ResetPasswordOutcome,
} from "@/context/backoffice/user/domain/ResetPasswordOutcome";
import { useFieldError } from "@/context/backoffice/user/infrastructure/ui/useFieldError";
import { FormField, serverViolationError } from "@/components/erpify";
import { PasswordInput } from "@/components/ui/PasswordInput";
import { AccessWall, AccessWallVariant } from "@/context/shared/error/infrastructure/ui";
import { SecuritySignal } from "@/context/shared/access/infrastructure/ui";
import { useSession } from "@/context/shared/access/application/useSession";
import { safeHref } from "@/context/shared/navigation/domain/safeHref";
import { Routes } from "@/context/shared/routing/domain/Routes";
import { useOnlineStatus } from "@/context/shared/connectivity/infrastructure/useOnlineStatus";
import { ConnectivityButton } from "@/context/shared/connectivity/infrastructure/ui/ConnectivityButton";
import { OfflineNotice } from "@/context/shared/connectivity/infrastructure/ui/OfflineNotice";
import { SecondStepCodeForm } from "./SecondStepCodeForm";

const RESET_REPOSITORY_KEY = "BackOfficeResetPasswordRepository";
const PASSWORD_FIELD = "password";

/**
 * Sets a new credential from the emailed reset link. The opaque token is read
 * once from `?token=` and passed straight to the use case — never parsed,
 * persisted, or rendered; the query string is then stripped from the address
 * bar so the token survives only in memory. A missing or dead token collapses
 * to the neutral invalid-link wall (indistinguishable from every other
 * dead-token reason); a suspended/deactivated account shows the matching wall,
 * and one the reset succeeded for without opening a session says so on its own;
 * a successful reset signs the user in and hands off to the
 * {@link SecuritySignal} success surface (which reports that other sessions
 * were closed).
 *
 * The link never bypasses an enabled second factor: the API answers
 * `second-factor-required` to a live token and an accepted password, spending
 * nothing, and the form asks for a code and repeats the same token and password
 * with it. The new password waits in this component's state for that step only.
 */
export function ResetPasswordForm() {
  const t = useTranslations("auth");
  const fieldError = useFieldError();
  const searchParams = useSearchParams();
  // Captured in state so the token outlives the URL strip below.
  const [token] = useState(() => searchParams.get("token"));
  // Drop the query string from the address bar and history entry so the token
  // cannot linger in browser history or leak through a Referer header.
  useEffect(() => {
    window.history.replaceState(null, "", window.location.pathname);
  }, []);
  const { login } = useSession();
  const online = useOnlineStatus();
  const purposeId = useId();
  const [reset, setReset] = useState(false);
  const [wall, setWall] = useState<AccessWallVariant | null>(null);
  const [requestFailed, setRequestFailed] = useState(false);
  // The new password the second step repeats; null outside that step.
  const [pendingPassword, setPendingPassword] = useState<string | null>(null);
  const [codeRefused, setCodeRefused] = useState(false);
  const [rateLimited, setRateLimited] = useState(false);
  // The password WAS changed and the probe after it could not confirm the session: the link is spent, so only a new
  // probe is offered, never the form again.
  const [sessionUnconfirmed, setSessionUnconfirmed] = useState(false);
  // In-flight latch: ConnectivityButton disables only the button, so pressing
  // Enter in the password field while a submit runs would re-fire the form and
  // reset the same token twice — the loser's 400 invalid-token would then tap
  // the invalid-link wall over the success surface. Read/written only in the
  // form's own submit handler.
  const submitting = useRef(false);
  const {
    register,
    handleSubmit,
    setError,
    resetField,
    formState: { errors, isSubmitting },
  } = useZodForm<ResetPasswordFormValues>(ResetPasswordSchema, {
    defaultValues: { password: "" },
  });

  const attempt = async (password: string, code?: string): Promise<ResetPasswordOutcome | null> => {
    // Render already guards `!token`; this keeps the closure total for TS.
    if (!token) return null;
    setRequestFailed(false);
    setCodeRefused(false);
    setRateLimited(false);
    const repo = container.get<ResetPasswordRepository>(RESET_REPOSITORY_KEY);
    try {
      return await repo.reset({ token, password, code });
    } catch {
      // A network/transport failure is not a reset outcome; surface a neutral,
      // retryable error instead of leaving the form silently unresponsive.
      setRequestFailed(true);
      return null;
    }
  };

  const settle = async (outcome: ResetPasswordOutcome, password: string): Promise<void> => {
    if (outcome.kind === ResetPasswordOutcomeKind.SECOND_FACTOR_REQUIRED) {
      setPendingPassword(password);
      return;
    }
    if (outcome.kind === ResetPasswordOutcomeKind.SECOND_FACTOR_REFUSED) {
      setCodeRefused(true);
      return;
    }
    if (outcome.kind === ResetPasswordOutcomeKind.RATE_LIMITED) {
      setRateLimited(true);
      return;
    }
    if (outcome.kind === ResetPasswordOutcomeKind.RESET) {
      // The password is changed and the link spent: neither is ever sent again.
      setPendingPassword(null);
      resetField(PASSWORD_FIELD);
      await confirmSession();
      return;
    }
    setPendingPassword(null);
    if (outcome.kind === ResetPasswordOutcomeKind.RESET_WITHOUT_ACCESS) {
      setWall(AccessWallVariant.PASSWORD_SET_SUSPENDED);
      return;
    }
    if (outcome.kind === ResetPasswordOutcomeKind.INVALID_LINK) {
      setWall(AccessWallVariant.INVALID_RESET_LINK);
      return;
    }
    if (outcome.kind === ResetPasswordOutcomeKind.SUSPENDED) {
      setWall(AccessWallVariant.SUSPENDED);
      return;
    }
    if (outcome.kind === ResetPasswordOutcomeKind.DEACTIVATED) {
      setWall(AccessWallVariant.DEACTIVATED);
      return;
    }
    // Validation error: map each password violation onto the same RHF error
    // channel client validation uses, moving focus to the field. A violation
    // that names no known field falls back to the generic retryable error.
    let mappedAny = false;
    for (const violation of outcome.violations) {
      if (violation.field === PASSWORD_FIELD) {
        setError(PASSWORD_FIELD, serverViolationError(violation), { shouldFocus: true });
        mappedAny = true;
      }
    }
    if (!mappedAny) setRequestFailed(true);
  };

  // The 204 has set the httpOnly session cookie; re-probe `/me` so the AuthProvider is authenticated before the
  // success CTA enters the ERP (otherwise RequireAuth would bounce the stale unauthenticated state). An unconfirmed
  // probe offers another probe, never the form: the link is spent.
  const confirmSession = async (): Promise<void> => {
    if (!(await login())) {
      setSessionUnconfirmed(true);
      return;
    }
    setSessionUnconfirmed(false);
    setReset(true);
  };

  const submitReset = handleSubmit(async (values) => {
    const outcome = await attempt(values.password);
    if (outcome !== null) await settle(outcome, values.password);
  });

  const submitCode = async (code: string): Promise<void> => {
    if (pendingPassword === null) return;
    const outcome = await attempt(pendingPassword, code);
    if (outcome !== null) await settle(outcome, pendingPassword);
  };

  const leaveSecondStep = (): void => {
    setPendingPassword(null);
    setCodeRefused(false);
    setRequestFailed(false);
    setRateLimited(false);
    resetField(PASSWORD_FIELD);
  };

  const onSubmit = (event: FormEvent<HTMLFormElement>) => {
    if (submitting.current) {
      event.preventDefault();
      return;
    }
    submitting.current = true;
    // handleSubmit's promise settles after a validation reject too, so releasing
    // the latch here (rather than inside the async body) also frees a submit that
    // never reached the port because client validation failed.
    return submitReset(event).finally(() => {
      submitting.current = false;
    });
  };

  if (!token) {
    return <AccessWall variant={AccessWallVariant.INVALID_RESET_LINK} />;
  }

  if (wall) {
    return <AccessWall variant={wall} />;
  }

  if (reset) {
    return <SecuritySignal title={t("reset.done")} testId="reset-password__success" />;
  }

  if (sessionUnconfirmed) {
    return (
      <div className="space-y-4" data-testid="reset-password-form__unconfirmed">
        <h1 className="text-foreground text-xl font-semibold">{t("reset.unconfirmed.title")}</h1>
        <p role="alert" className="text-warning-strong text-sm">
          {t("reset.unconfirmed.body")}
        </p>
        <button
          type="button"
          className="text-sm underline underline-offset-2"
          onClick={() => void confirmSession()}
          aria-label={t("reset.unconfirmed.continue")}
          title={t("reset.unconfirmed.continue")}
          data-testid="reset-password-form__continue"
        >
          {t("reset.unconfirmed.continue")}
        </button>
        <Link
          href={safeHref(Routes.LOGIN)}
          className="block text-sm underline underline-offset-2"
          aria-label={t("wall.signIn")}
          title={t("wall.signInHint")}
          data-testid="reset-password-form__sign-in"
        >
          {t("wall.signIn")}
        </Link>
      </div>
    );
  }

  if (pendingPassword !== null) {
    return (
      <SecondStepCodeForm
        testIdPrefix="reset-password-form"
        description={t("reset.secondStep.description")}
        submitLabel={t("reset.secondStep.submit")}
        refused={codeRefused}
        rateLimited={rateLimited}
        requestFailed={requestFailed}
        onSubmit={submitCode}
        onCancel={leaveSecondStep}
        cancelLabel={t("common.back")}
      />
    );
  }

  return (
    <form
      onSubmit={onSubmit}
      className="space-y-4"
      noValidate
      aria-describedby={purposeId}
      data-testid="reset-password-form"
    >
      <h1 className="text-foreground text-xl font-semibold">{t("reset.title")}</h1>
      <p id={purposeId} className="text-muted-foreground text-sm">
        {t("reset.purpose")}
      </p>
      {requestFailed ? (
        <p
          role="alert"
          className="text-danger-strong text-sm"
          data-testid="reset-password-form__error"
        >
          {t("common.requestFailed")}
        </p>
      ) : null}
      {rateLimited ? (
        <p
          role="alert"
          className="text-warning-strong text-sm"
          data-testid="reset-password-form__rate-limited"
        >
          {t("common.rateLimited")}
        </p>
      ) : null}
      <FormField
        name={PASSWORD_FIELD}
        label={t("reset.password")}
        required
        error={fieldError(errors.password)}
      >
        <PasswordInput
          autoComplete="new-password"
          defaultRevealed
          toggleTestId="reset-password-form__password-toggle"
          {...register(PASSWORD_FIELD)}
          data-testid="reset-password-form__password"
        />
      </FormField>
      {online ? null : <OfflineNotice testId="reset-password-form__offline" />}
      <ConnectivityButton
        loading={isSubmitting}
        disabled={!online}
        testId="reset-password-form__submit"
      >
        {t("reset.submit")}
      </ConnectivityButton>
    </form>
  );
}
