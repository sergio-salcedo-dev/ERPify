"use client";

import { useState } from "react";
import { useRouter } from "next/navigation";
import Link from "next/link";
import { useTranslations } from "next-intl";
import { useZodForm } from "@/context/shared/validation/infrastructure";
import {
  LoginSchema,
  type LoginFormValues,
} from "@/context/backoffice/user/application/schemas/auth/LoginSchema";
import { USER_EMAIL_MAX_LENGTH } from "@/context/backoffice/user/application/schemas/UserCreateSchema";
import { container } from "@/context/shared/dependency-injection/infrastructure/Container";
import type { LoginRepository } from "@/context/backoffice/user/domain/LoginRepository";
import type { LoginCredentials } from "@/context/backoffice/user/domain/LoginCredentials";
import { LoginOutcomeKind, type LoginOutcome } from "@/context/backoffice/user/domain/LoginOutcome";
import { FormField } from "@/components/erpify";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { PasswordInput } from "@/components/ui/PasswordInput";
import { AccessWall, AccessWallVariant } from "@/context/shared/error/infrastructure/ui";
import { useSession } from "@/context/shared/access/application/useSession";
import { Routes } from "@/context/shared/routing/domain/Routes";
import { toastNotifier } from "@/context/shared/notification/infrastructure/Toast";
import { safeHref } from "@/context/shared/navigation/domain/safeHref";
import { safeInternalPath } from "@/context/shared/navigation/domain/safeInternalPath";
import { SecondStepCodeForm } from "./SecondStepCodeForm";

/** The credential the second step repeats. Held in this component's state only, and dropped on leaving the step. */
interface PendingCredentials {
  email: string;
  password: string;
}

/** The schema issue codes the email field's copy tells apart; any other issue reads as a missing value. */
const EMAIL_TOO_LONG = "too_big";
const EMAIL_MALFORMED = "invalid_format";

/**
 * The back-office sign-in. An identity holding an enabled second factor answers a correct password with
 * `second-factor-required` and no session; the form then asks for a code and sends the SAME email and password again
 * with it, because the API keeps no half-finished sign-in. The credential lives in this component's state for the
 * length of that step — never storage, never the URL, not even the form's own field state — and is dropped when the
 * step is left or completed.
 *
 * A sign-in the server accepted is never sent again: when the session probe that follows it fails, the form offers to
 * probe again, because re-posting would present a spent code (and, for a recovery code, one that is gone).
 */
export function LoginForm({
  accessUnconfirmed = false,
}: Readonly<{
  /** The person did not ask to be here: a change of organization got no answer and left them without a session. */
  accessUnconfirmed?: boolean;
}>) {
  const t = useTranslations("auth");
  const router = useRouter();
  const { login } = useSession();
  const [wall, setWall] = useState<AccessWallVariant | null>(null);
  // The wall was left through its own "Sign in": the control that did it is gone, so the form takes the focus.
  const [returnedFromWall, setReturnedFromWall] = useState(false);
  const [credentialsError, setCredentialsError] = useState(false);
  const [requestFailed, setRequestFailed] = useState(false);
  const [rateLimited, setRateLimited] = useState(false);
  const [pending, setPending] = useState<PendingCredentials | null>(null);
  const [codeRefused, setCodeRefused] = useState(false);
  // The server signed this device in and the probe after it could not confirm it: only a new probe is offered.
  const [sessionUnconfirmed, setSessionUnconfirmed] = useState(false);
  const {
    register,
    handleSubmit,
    resetField,
    formState: { errors, isSubmitting },
  } = useZodForm<LoginFormValues>(LoginSchema, { defaultValues: { email: "", password: "" } });

  // The schema says which rule a value broke; the sentence is this screen's, in the reader's language.
  const emailError = (): string | undefined => {
    const issue = errors.email?.type;
    if (issue === undefined) return undefined;
    if (issue === EMAIL_TOO_LONG) return t("login.email.tooLong", { max: USER_EMAIL_MAX_LENGTH });
    if (issue === EMAIL_MALFORMED) return t("login.email.invalid");
    return t("login.email.required");
  };

  const clearNotices = (): void => {
    setCredentialsError(false);
    setRequestFailed(false);
    setRateLimited(false);
    setCodeRefused(false);
    setSessionUnconfirmed(false);
  };

  const leaveSecondStep = (): void => {
    setPending(null);
    clearNotices();
  };

  const leaveWall = (): void => {
    setWall(null);
    setReturnedFromWall(true);
  };

  const attempt = async (credentials: LoginCredentials): Promise<LoginOutcome | null> => {
    clearNotices();
    const repo = container.get<LoginRepository>("BackOfficeLoginRepository");
    try {
      return await repo.login(credentials);
    } catch {
      // A network/transport failure is not a login outcome; surface a neutral,
      // retryable error instead of leaving the form silently unresponsive.
      setRequestFailed(true);
      return null;
    }
  };

  const enter = async (): Promise<void> => {
    // The 204 has set the httpOnly session cookie; hydrate the real identity
    // from `/me` (no fabricated ADMIN) before leaving the login page.
    if (!(await login())) {
      // The probe answered with no live session, so there is no sign-in to announce:
      // toasting and navigating here would hand RequireAuth an unauthenticated
      // provider, which bounces the user straight back to this page.
      setSessionUnconfirmed(true);
      return;
    }
    setSessionUnconfirmed(false);
    toastNotifier.success(t("login.signedIn"));
    // Return to the deep link RequireAuth stashed in `?next=`, falling back to
    // the back-office root. safeInternalPath rejects any off-origin target.
    const next = new URLSearchParams(globalThis.location.search).get("next");
    router.push(safeHref(safeInternalPath(next, Routes.BACKOFFICE)));
  };

  /** The outcomes both steps share; answers whether it handled `outcome`. */
  const settle = async (outcome: LoginOutcome): Promise<boolean> => {
    if (outcome.kind === LoginOutcomeKind.AUTHENTICATED) {
      // Whatever the probe says next, this credential is done with: it is never posted again.
      setPending(null);
      resetField("password");
      await enter();
      return true;
    }
    if (
      outcome.kind === LoginOutcomeKind.SUSPENDED ||
      outcome.kind === LoginOutcomeKind.DEACTIVATED
    ) {
      setPending(null);
      resetField("password");
      setWall(
        outcome.kind === LoginOutcomeKind.SUSPENDED
          ? AccessWallVariant.SUSPENDED
          : AccessWallVariant.DEACTIVATED,
      );
      return true;
    }
    if (outcome.kind === LoginOutcomeKind.REQUEST_FAILED) {
      // The credentials were accepted but the server hit a transient fault finalising the
      // session (e.g. a 503); surface the neutral retryable error, not "invalid credentials".
      setRequestFailed(true);
      return true;
    }
    if (outcome.kind === LoginOutcomeKind.RATE_LIMITED) {
      setRateLimited(true);
      return true;
    }
    return false;
  };

  const onSubmit = handleSubmit(async (values) => {
    const credentials = { email: values.email, password: values.password };
    const outcome = await attempt(credentials);
    if (outcome === null || (await settle(outcome))) return;
    if (outcome.kind === LoginOutcomeKind.SECOND_FACTOR_REQUIRED) {
      // The step holds the credential in its own state; the field gives up its copy.
      resetField("password");
      setPending(credentials);
      return;
    }
    setCredentialsError(true);
  });

  const submitCode = async (code: string): Promise<void> => {
    if (pending === null) return;
    const outcome = await attempt({ ...pending, code });
    if (outcome === null || (await settle(outcome))) return;
    // A refused code is answered exactly as a wrong password, and so is a password changed
    // in between: the step says what the user can act on and keeps the credential for
    // another code, while "Start over" is the way back to the password.
    setCodeRefused(true);
  };

  if (wall) {
    return <AccessWall variant={wall} onSignIn={leaveWall} />;
  }

  if (pending) {
    return (
      <SecondStepCodeForm
        testIdPrefix="login-form"
        description={t("login.secondStep.description")}
        submitLabel={t("login.secondStep.submit")}
        refused={codeRefused}
        rateLimited={rateLimited}
        requestFailed={requestFailed}
        onSubmit={submitCode}
        onCancel={leaveSecondStep}
        cancelLabel={t("login.secondStep.startOver")}
      />
    );
  }

  if (sessionUnconfirmed) {
    return (
      <div className="space-y-4" data-testid="login-form__unconfirmed">
        <h1 className="text-foreground text-xl font-semibold">{t("login.unconfirmed.title")}</h1>
        <p role="alert" className="text-warning-strong text-sm">
          {t("login.unconfirmed.body")}
        </p>
        <Button
          type="button"
          className="w-full"
          onClick={() => void enter()}
          aria-label={t("login.unconfirmed.continueLabel")}
          title={t("login.unconfirmed.continueLabel")}
          data-testid="login-form__continue"
        >
          {t("login.unconfirmed.continue")}
        </Button>
      </div>
    );
  }

  return (
    <form onSubmit={onSubmit} className="space-y-4" noValidate data-testid="login-form">
      <h1 className="text-foreground text-xl font-semibold">{t("login.title")}</h1>
      {accessUnconfirmed ? (
        <p
          role="alert"
          className="text-warning-strong text-sm"
          data-testid="login-form__access-unconfirmed"
        >
          {t("login.accessUnconfirmed")}
        </p>
      ) : null}
      {credentialsError ? (
        <p role="alert" className="text-danger-strong text-sm" data-testid="login-form__error">
          {t("login.invalidCredentials")}
        </p>
      ) : null}
      {requestFailed ? (
        <p
          role="alert"
          className="text-danger-strong text-sm"
          data-testid="login-form__request-error"
        >
          {t("login.requestFailed")}
        </p>
      ) : null}
      <FormField name="email" label={t("login.email.label")} required error={emailError()}>
        <Input
          type="email"
          autoComplete="email"
          // eslint-disable-next-line jsx-a11y/no-autofocus
          autoFocus={returnedFromWall}
          {...register("email")}
          data-testid="login-form__email"
        />
      </FormField>
      <FormField
        name="password"
        label={t("login.password.label")}
        required
        error={errors.password ? t("login.password.required") : undefined}
      >
        <PasswordInput
          autoComplete="current-password"
          defaultRevealed={false}
          toggleTestId="login-form__password-toggle"
          {...register("password")}
          data-testid="login-form__password"
        />
      </FormField>
      <Button
        type="submit"
        disabled={isSubmitting}
        className="w-full"
        data-testid="login-form__submit"
      >
        {t("login.submit")}
      </Button>
      <div className="flex flex-wrap gap-x-4 gap-y-1 text-sm">
        <Link href={safeHref(Routes.FORGOT_PASSWORD)} className="text-brand">
          {t("login.forgotPassword")}
        </Link>
        <Link
          href={safeHref(Routes.RECOVERY)}
          className="text-brand"
          data-testid="login-form__recovery-link"
        >
          {t("login.useRecoverySecret")}
        </Link>
      </div>
    </form>
  );
}
