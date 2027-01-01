"use client";

import { useEffect, useId, useState } from "react";
import Link from "next/link";
import { useSearchParams } from "next/navigation";
import { useTranslations } from "next-intl";
import { useZodForm } from "@/context/shared/validation/infrastructure";
import {
  AcceptInvitationSchema,
  type AcceptInvitationFormValues,
} from "@/context/backoffice/user/application/schemas/auth/AcceptInvitationSchema";
import { container } from "@/context/shared/dependency-injection/infrastructure/Container";
import type { AcceptInvitationRepository } from "@/context/backoffice/user/domain/AcceptInvitationRepository";
import {
  AcceptInvitationOutcomeKind,
  type AcceptInvitationOutcome,
} from "@/context/backoffice/user/domain/AcceptInvitationOutcome";
import { useFieldError } from "@/context/backoffice/user/infrastructure/ui/useFieldError";
import { FormField, serverViolationError } from "@/components/erpify";
import { PasswordInput } from "@/components/ui/PasswordInput";
import { AccessWall, AccessWallVariant } from "@/context/shared/error/infrastructure/ui";
import { SecuritySignal } from "@/context/shared/access/infrastructure/ui";
import { useSession } from "@/context/shared/access/application/useSession";
import { useOnlineStatus } from "@/context/shared/connectivity/infrastructure/useOnlineStatus";
import { ConnectivityButton } from "@/context/shared/connectivity/infrastructure/ui/ConnectivityButton";
import { OfflineNotice } from "@/context/shared/connectivity/infrastructure/ui/OfflineNotice";
import { safeHref } from "@/context/shared/navigation/domain/safeHref";
import { Routes } from "@/context/shared/routing/domain/Routes";
import { Button } from "@/components/ui/button";
import { AcceptWithAccountForm } from "./AcceptWithAccountForm";
import { UnconfirmedSession } from "./UnconfirmedSession";

const ACCEPT_REPOSITORY_KEY = "BackOfficeAcceptInvitationRepository";
const PASSWORD_FIELD = "password";

/** Who the screen takes the reader for: it offers both ways, and only the API knows. */
const Reader = {
  NEWCOMER: "newcomer",
  SAYS_THEY_HAVE_AN_ACCOUNT: "says-they-have-an-account",
  HAS_AN_ACCOUNT: "has-an-account",
} as const;
type Reader = (typeof Reader)[keyof typeof Reader];

/** What the last attempt left to say above the form; one at a time, cleared by the next. */
const Notice = { REQUEST_FAILED: "request-failed", RATE_LIMITED: "rate-limited" } as const;
type Notice = (typeof Notice)[keyof typeof Notice];

/**
 * Accepts an invitation: by choosing the password of a new account, or by proving
 * the one the reader has ({@link AcceptWithAccountForm}). They can say that they
 * have one from the start, which tells them nothing they did not know; whoever
 * does not is sent there once the API says that the address has one. Neither form
 * can name the organization, so both point to the mail, which does. The opaque token is
 * read once from `?token=` and passed straight to the use case — never parsed,
 * persisted, or rendered; the query string is then stripped from the address
 * bar so the token survives only in memory. A missing or dead token collapses
 * to the neutral invalid-link wall (indistinguishable from every other
 * dead-token reason); a successful accept hands off to the
 * {@link SecuritySignal} success surface.
 */
export function TokenActionScreen() {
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
  const [accepted, setAccepted] = useState(false);
  const [sessionUnconfirmed, setSessionUnconfirmed] = useState(false);
  const [reader, setReader] = useState<Reader>(Reader.NEWCOMER);
  const [cameBack, setCameBack] = useState(false);
  const [wall, setWall] = useState<AccessWallVariant | null>(null);
  const [notice, setNotice] = useState<Notice | null>(null);
  const {
    register,
    handleSubmit,
    resetField,
    setError,
    formState: { errors, isSubmitting },
  } = useZodForm<AcceptInvitationFormValues>(AcceptInvitationSchema, {
    defaultValues: { password: "" },
  });

  // The 204 has set the httpOnly session cookie; re-probe `/me` so the
  // AuthProvider is authenticated before the success CTA enters the ERP
  // (otherwise RequireAuth would bounce the stale unauthenticated state).
  // The link is spent by then, so an unconfirmed probe replaces the form rather
  // than leave one on screen that can only be refused as a dead link.
  const enter = async (): Promise<void> => {
    const confirmed = Boolean(await login());
    setAccepted(confirmed);
    setSessionUnconfirmed(!confirmed);
  };

  const onSubmit = handleSubmit(async (values) => {
    // Render already guards `!token`; this keeps the closure total for TS.
    if (!token) return;
    setNotice(null);
    const repo = container.get<AcceptInvitationRepository>(ACCEPT_REPOSITORY_KEY);
    let outcome: AcceptInvitationOutcome;
    try {
      outcome = await repo.accept({ token, password: values.password });
    } catch {
      // A network/transport failure is not an accept outcome; surface a neutral,
      // retryable error instead of leaving the form silently unresponsive.
      setNotice(Notice.REQUEST_FAILED);
      return;
    }

    if (outcome.kind === AcceptInvitationOutcomeKind.ACCEPTED) {
      await enter();
      return;
    }
    if (outcome.kind === AcceptInvitationOutcomeKind.INVALID_LINK) {
      setWall(AccessWallVariant.INVALID_LINK);
      return;
    }
    if (outcome.kind === AcceptInvitationOutcomeKind.ACCEPTED_WITHOUT_ACCESS) {
      setWall(AccessWallVariant.PASSWORD_SET_SUSPENDED);
      return;
    }
    if (outcome.kind === AcceptInvitationOutcomeKind.EXISTING_ACCOUNT) {
      setReader(Reader.HAS_AN_ACCOUNT);
      return;
    }
    if (outcome.kind === AcceptInvitationOutcomeKind.ALREADY_MEMBER) {
      setWall(AccessWallVariant.ALREADY_MEMBER);
      return;
    }
    if (outcome.kind === AcceptInvitationOutcomeKind.RATE_LIMITED) {
      setNotice(Notice.RATE_LIMITED);
      return;
    }
    if (outcome.kind !== AcceptInvitationOutcomeKind.VALIDATION_ERROR) {
      setNotice(Notice.REQUEST_FAILED);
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
    if (!mappedAny) setNotice(Notice.REQUEST_FAILED);
  });

  if (!token) {
    return <AccessWall variant={AccessWallVariant.INVALID_LINK} />;
  }

  if (wall) {
    return <AccessWall variant={wall} />;
  }

  if (accepted) {
    return <SecuritySignal testId="accept-invitation__success" />;
  }

  if (sessionUnconfirmed) {
    return (
      <UnconfirmedSession
        testIdPrefix="accept-invitation"
        title={t("accept.unconfirmed.title")}
        body={t("accept.unconfirmed.body")}
        continueText={t("accept.unconfirmed.continue")}
        onContinue={() => void enter()}
      >
        <Link
          href={safeHref(Routes.LOGIN)}
          className="text-sm underline underline-offset-2 inline-flex items-center any-pointer-coarse:min-h-11"
          aria-label={t("wall.signIn")}
          title={t("wall.signInHint")}
          data-testid="accept-invitation__sign-in"
        >
          {t("wall.signIn")}
        </Link>
      </UnconfirmedSession>
    );
  }

  if (reader !== Reader.NEWCOMER) {
    return (
      <AcceptWithAccountForm
        token={token}
        onAccepted={enter}
        onRefused={setWall}
        onNoAccount={
          reader === Reader.SAYS_THEY_HAVE_AN_ACCOUNT
            ? () => {
                setCameBack(true);
                setReader(Reader.NEWCOMER);
              }
            : undefined
        }
      />
    );
  }

  return (
    <form
      onSubmit={onSubmit}
      className="space-y-4"
      noValidate
      aria-describedby={purposeId}
      data-testid="accept-invitation-form"
    >
      <h1 className="text-foreground text-xl font-semibold">{t("accept.title")}</h1>
      <p id={purposeId} className="text-muted-foreground text-sm">
        {t("accept.purpose")} {t("accept.whichOrganization")}
      </p>
      {notice === Notice.REQUEST_FAILED ? (
        <p
          role="alert"
          className="text-danger-strong text-sm"
          data-testid="accept-invitation-form__error"
        >
          {t("common.requestFailed")}
        </p>
      ) : null}
      {notice === Notice.RATE_LIMITED ? (
        <p
          role="alert"
          className="text-warning-strong text-sm"
          data-testid="accept-invitation-form__rate-limited"
        >
          {t("accept.rateLimited")}
        </p>
      ) : null}
      <FormField
        name={PASSWORD_FIELD}
        label={t("accept.password")}
        required
        error={fieldError(errors.password)}
      >
        <PasswordInput
          // Coming back, the button that was pressed is gone; on arrival the page announces itself first.
          // eslint-disable-next-line jsx-a11y/no-autofocus
          autoFocus={cameBack}
          autoComplete="new-password"
          defaultRevealed
          toggleTestId="accept-invitation-form__password-toggle"
          {...register(PASSWORD_FIELD)}
          data-testid="accept-invitation-form__password"
        />
      </FormField>
      {online ? null : <OfflineNotice testId="accept-invitation-form__offline" />}
      <ConnectivityButton
        loading={isSubmitting}
        disabled={!online}
        testId="accept-invitation-form__submit"
      >
        {t("accept.submit")}
      </ConnectivityButton>
      <Button
        type="button"
        variant="outline"
        className="w-full"
        onClick={() => {
          setNotice(null);
          resetField(PASSWORD_FIELD);
          setReader(Reader.SAYS_THEY_HAVE_AN_ACCOUNT);
        }}
        aria-label={t("accept.haveAccount")}
        title={t("accept.haveAccount")}
        data-testid="accept-invitation-form__have-account"
      >
        {t("accept.haveAccount")}
      </Button>
    </form>
  );
}
