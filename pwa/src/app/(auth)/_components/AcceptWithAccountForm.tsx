"use client";

import { type FormEvent, useId, useRef, useState } from "react";
import Link from "next/link";
import { useTranslations } from "next-intl";
import { useZodForm } from "@/context/shared/validation/infrastructure";
import {
  AcceptWithAccountSchema,
  type AcceptWithAccountFormValues,
} from "@/context/backoffice/user/application/schemas/auth/AcceptWithAccountSchema";
import { container } from "@/context/shared/dependency-injection/infrastructure/Container";
import type { AcceptInvitationRepository } from "@/context/backoffice/user/domain/AcceptInvitationRepository";
import {
  AcceptInvitationOutcomeKind,
  type AcceptInvitationOutcome,
} from "@/context/backoffice/user/domain/AcceptInvitationOutcome";
import { useFieldError } from "@/context/backoffice/user/infrastructure/ui/useFieldError";
import { FormField } from "@/components/erpify";
import { Button } from "@/components/ui/button";
import { PasswordInput } from "@/components/ui/PasswordInput";
import { AccessWallVariant } from "@/context/shared/error/infrastructure/ui";
import { safeHref } from "@/context/shared/navigation/domain/safeHref";
import { Routes } from "@/context/shared/routing/domain/Routes";
import { useOnlineStatus } from "@/context/shared/connectivity/infrastructure/useOnlineStatus";
import { ConnectivityButton } from "@/context/shared/connectivity/infrastructure/ui/ConnectivityButton";
import { OfflineNotice } from "@/context/shared/connectivity/infrastructure/ui/OfflineNotice";
import { SecondStepCodeForm } from "./SecondStepCodeForm";

const ACCEPT_REPOSITORY_KEY = "BackOfficeAcceptInvitationRepository";
const PASSWORD_FIELD = "currentPassword";
const TEST_ID = "accept-with-account-form";

/** Why the last attempt did not go through; one at a time, cleared by the next. */
const Notice = {
  REQUEST_FAILED: "request-failed",
  RATE_LIMITED: "rate-limited",
  CREDENTIAL_REFUSED: "wrong-password",
  CODE_REFUSED: "code-refused",
} as const;
type Notice = (typeof Notice)[keyof typeof Notice];

interface AcceptWithAccountFormProps {
  /** The opaque token of the link, held by the screen. */
  token: string;
  /** The server opened the session, and the link is spent. */
  onAccepted: () => Promise<void>;
  /** The link ends here, on a wall that says why. */
  onRefused: (wall: AccessWallVariant) => void;
  /** The way back of somebody who said that they had an account; none when it was the API that said it. */
  onNoAccount?: () => void;
}

/**
 * Accepting an invitation as somebody who has an account already: the password they sign in with, and a code when that
 * account has two-step verification on. The organization is added to the account, which keeps its password.
 *
 * The API weighs nothing it did not receive, so the password waits in this component's state while the code is typed
 * and both are sent together; a wrong one of either sends nobody back to the mail, since the link is still good.
 */
export function AcceptWithAccountForm({
  token,
  onAccepted,
  onRefused,
  onNoAccount,
}: Readonly<AcceptWithAccountFormProps>) {
  const t = useTranslations("auth");
  const fieldError = useFieldError();
  const online = useOnlineStatus();
  const purposeId = useId();
  const [notice, setNotice] = useState<Notice | null>(null);
  // The password the second step repeats; null outside that step.
  const [pendingPassword, setPendingPassword] = useState<string | null>(null);
  // In-flight latch: pressing Enter again while a submit runs would spend the link twice, and the loser's refusal
  // would then cover the success.
  const submitting = useRef(false);
  const {
    register,
    handleSubmit,
    resetField,
    formState: { errors, isSubmitting },
  } = useZodForm<AcceptWithAccountFormValues>(AcceptWithAccountSchema, {
    defaultValues: { currentPassword: "" },
  });

  const attempt = async (currentPassword: string, code?: string): Promise<void> => {
    setNotice(null);
    const repo = container.get<AcceptInvitationRepository>(ACCEPT_REPOSITORY_KEY);
    try {
      await settle(await repo.accept({ token, currentPassword, code }), currentPassword, code);
    } catch {
      // A network/transport failure is not an accept outcome.
      setNotice(Notice.REQUEST_FAILED);
    }
  };

  const settle = async (
    outcome: AcceptInvitationOutcome,
    currentPassword: string,
    code?: string,
  ): Promise<void> => {
    switch (outcome.kind) {
      case AcceptInvitationOutcomeKind.ACCEPTED:
        return onAccepted();
      case AcceptInvitationOutcomeKind.ACCEPTED_WITHOUT_ACCESS:
        return onRefused(AccessWallVariant.SUSPENDED);
      case AcceptInvitationOutcomeKind.INVALID_LINK:
        return onRefused(AccessWallVariant.INVALID_LINK);
      case AcceptInvitationOutcomeKind.ALREADY_MEMBER:
        return onRefused(AccessWallVariant.ALREADY_MEMBER);
      case AcceptInvitationOutcomeKind.CODE_NEEDED:
        setPendingPassword(currentPassword);
        if (code !== undefined) setNotice(Notice.CODE_REFUSED);
        return;
      case AcceptInvitationOutcomeKind.CREDENTIAL_REFUSED:
        setPendingPassword(null);
        resetField(PASSWORD_FIELD);
        return setNotice(Notice.CREDENTIAL_REFUSED);
      case AcceptInvitationOutcomeKind.RATE_LIMITED:
        return setNotice(Notice.RATE_LIMITED);
      default:
        setNotice(Notice.REQUEST_FAILED);
    }
  };

  const submitPassword = handleSubmit((values) => attempt(values.currentPassword));

  const onSubmit = (event: FormEvent<HTMLFormElement>) => {
    if (submitting.current) {
      event.preventDefault();
      return;
    }
    submitting.current = true;
    return submitPassword(event).finally(() => {
      submitting.current = false;
    });
  };

  if (pendingPassword !== null) {
    return (
      <SecondStepCodeForm
        testIdPrefix={TEST_ID}
        description={t("acceptWithAccount.secondStep.description")}
        submitLabel={t("acceptWithAccount.secondStep.submit")}
        refused={notice === Notice.CODE_REFUSED}
        rateLimited={notice === Notice.RATE_LIMITED}
        requestFailed={notice === Notice.REQUEST_FAILED}
        onSubmit={(code) => attempt(pendingPassword, code)}
        onCancel={() => {
          setPendingPassword(null);
          setNotice(null);
          resetField(PASSWORD_FIELD);
        }}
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
      data-testid={TEST_ID}
    >
      <h1 className="text-foreground text-xl font-semibold">
        {onNoAccount ? t("acceptWithAccount.titleChosen") : t("acceptWithAccount.title")}
      </h1>
      <p id={purposeId} className="text-muted-foreground text-sm">
        {t("acceptWithAccount.purpose")} {t("accept.whichOrganization")}
      </p>
      {notice === Notice.REQUEST_FAILED ? (
        <p role="alert" className="text-danger-strong text-sm" data-testid={`${TEST_ID}__error`}>
          {t("common.requestFailed")}
        </p>
      ) : null}
      {notice === Notice.RATE_LIMITED ? (
        <p
          role="alert"
          className="text-warning-strong text-sm"
          data-testid={`${TEST_ID}__rate-limited`}
        >
          {t("accept.rateLimited")}
        </p>
      ) : null}
      {notice === Notice.CREDENTIAL_REFUSED ? (
        <p
          role="alert"
          className="text-danger-strong text-sm"
          data-testid={`${TEST_ID}__wrong-password`}
        >
          {t("acceptWithAccount.wrongPassword")}
        </p>
      ) : null}
      <FormField
        name={PASSWORD_FIELD}
        label={t("acceptWithAccount.password")}
        required
        error={fieldError(errors.currentPassword)}
      >
        <PasswordInput
          // The form replaces the one just submitted and asks for this one value, so it takes the focus.
          // eslint-disable-next-line jsx-a11y/no-autofocus
          autoFocus
          autoComplete="current-password"
          toggleTestId={`${TEST_ID}__password-toggle`}
          {...register(PASSWORD_FIELD)}
          data-testid={`${TEST_ID}__password`}
        />
      </FormField>
      {online ? null : <OfflineNotice testId={`${TEST_ID}__offline`} />}
      <ConnectivityButton loading={isSubmitting} disabled={!online} testId={`${TEST_ID}__submit`}>
        {t("acceptWithAccount.submit")}
      </ConnectivityButton>
      {onNoAccount ? (
        <Button
          type="button"
          variant="outline"
          className="w-full"
          onClick={onNoAccount}
          aria-label={t("acceptWithAccount.noAccount")}
          title={t("acceptWithAccount.noAccount")}
          data-testid={`${TEST_ID}__no-account`}
        >
          {t("acceptWithAccount.noAccount")}
        </Button>
      ) : null}
      <p className="text-muted-foreground text-sm">
        <Link
          href={safeHref(Routes.FORGOT_PASSWORD)}
          className="underline underline-offset-2"
          aria-label={t("login.forgotPassword")}
          title={t("login.forgotPassword")}
          data-testid={`${TEST_ID}__forgot-password`}
        >
          {t("login.forgotPassword")}
        </Link>{" "}
        {t("acceptWithAccount.afterReset")}
      </p>
    </form>
  );
}
