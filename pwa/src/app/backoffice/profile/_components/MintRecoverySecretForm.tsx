"use client";

import { type FormEvent, useCallback, useRef, useState, useSyncExternalStore } from "react";
import { useTranslations } from "next-intl";
import { useFieldError } from "@/context/backoffice/user/infrastructure/ui/useFieldError";
import { container } from "@/context/shared/dependency-injection/infrastructure/Container";
import {
  RECOVERY_SECRET_REPOSITORY_KEY,
  type RecoverySecretRepository,
} from "@/context/shared/access/domain/RecoverySecretRepository";
import type { MintedRecoverySecret } from "@/context/shared/access/domain/RecoverySecret";
import { HttpError } from "@/context/shared/http-client/domain/HttpError";
import type { ProblemDetails } from "@/context/shared/error/domain/ProblemDetails";
import { useZodForm } from "@/context/shared/validation/infrastructure";
import {
  MintRecoverySecretSchema,
  type MintRecoverySecretFormValues,
} from "@/context/backoffice/user/application/schemas/auth/MintRecoverySecretSchema";
import { FormField, Spinner } from "@/components/erpify";
import { PasswordInput } from "@/components/ui/PasswordInput";
import { Button } from "@/components/ui/button";
import {
  SECOND_FACTOR_CODE_RENEW_MESSAGE,
  SECOND_FACTOR_CODE_REQUIRED_MESSAGE,
} from "@/context/backoffice/user/application/schemas/auth/secondFactorCode";
import {
  isInvalidSecondFactorCode,
  useFocusCodeWhenAsked,
  useSecondFactorProof,
} from "@/context/shared/access/application/useSecondFactorProof";
import { SecondFactorCodeField } from "@/context/shared/access/infrastructure/ui/SecondFactorCodeField";

/** The problem type the API hangs on the password field rather than on a `violations[]` entry. */
const INVALID_CURRENT_PASSWORD = "invalid-current-password";

// Stable no-op subscribe: the "has the client hydrated" flag never changes after the hydration
// commit, so `useSyncExternalStore` needs only its server (`false`) vs client (`true`) snapshots.
const emptySubscribe = () => () => {};

interface MintRecoverySecretFormProps {
  /** Hands the once-only plaintext straight to the surface that reveals it. */
  onMinted: (minted: MintedRecoverySecret) => void;
  /** Every failure this form cannot hang on its own field, for the owner's banner. */
  onProblem: (problem: ProblemDetails) => void;
}

/**
 * Mints the signed-in account's recovery secret, proving ownership with the current password.
 * It talks to the `RecoverySecretRepository` port and never inspects a status code: a wrong
 * password arrives as a problem `type` and is hung on the field the user typed it in, while
 * everything else — a second mint, a spent rate-limit budget — goes to the owner's persistent
 * banner with its correlation id.
 *
 * The plaintext is passed upward and never held here, so it lives in exactly one component's
 * state for exactly as long as that component shows it.
 */
export function MintRecoverySecretForm({
  onMinted,
  onProblem,
}: Readonly<MintRecoverySecretFormProps>) {
  const t = useTranslations("profile");
  const fieldError = useFieldError();
  // A failure that is not an `HttpError` is not this form's to explain — a broken container
  // binding is not a rejected password. Parking it here and re-throwing during render hands it
  // to the segment error boundary, the surface this application already built for "something
  // broke"; throwing from the submit callback would only reject a promise nobody awaits, and
  // the button would appear to do nothing.
  const [fatal, setFatal] = useState<unknown>(null);
  const { asksForCode, demandCode } = useSecondFactorProof();

  // Until React wires the submit handler, a native submit performs a GET that would put the
  // password into the URL, history and access logs. Gating the submit button on hydration stops
  // any submit — click or Enter — from firing that native GET.
  const hydrated = useSyncExternalStore(
    emptySubscribe,
    () => true,
    () => false,
  );

  // In-flight latch: `disabled` lands on the next React commit, so holding Enter in the password
  // field presents the same password twice before the button ever greys out. The second attempt
  // spends another unit of `password_change_per_identity` — the only ceiling on guessing this
  // password from a live session, and one that does not feed the persisted lockout.
  const submitting = useRef(false);

  const {
    register,
    handleSubmit,
    setError,
    setValue,
    setFocus,
    formState: { errors, isSubmitting },
  } = useZodForm<MintRecoverySecretFormValues>(MintRecoverySecretSchema, {
    defaultValues: { currentPassword: "", code: "" },
  });

  const focusCode = useCallback(() => setFocus("code"), [setFocus]);
  useFocusCodeWhenAsked(asksForCode, focusCode);

  const submitMint = handleSubmit(async ({ currentPassword, code }) => {
    if (asksForCode && !code?.trim()) {
      setError(
        "code",
        { type: "required", message: SECOND_FACTOR_CODE_REQUIRED_MESSAGE },
        { shouldFocus: true },
      );
      return;
    }
    try {
      const secrets = container.get<RecoverySecretRepository>(RECOVERY_SECRET_REPOSITORY_KEY);
      onMinted(await secrets.mint(asksForCode ? { currentPassword, code } : { currentPassword }));
    } catch (error) {
      if (!(error instanceof HttpError)) {
        setFatal(() => error);
        return;
      }
      const { problem } = error;
      // A code that reached the server is spent or counted: the field is emptied so it is never resent, and a
      // failure that was not the code's says so on the field.
      if (asksForCode) {
        setValue("code", "");
        if (!isInvalidSecondFactorCode(problem)) {
          setError("code", { type: "server", message: SECOND_FACTOR_CODE_RENEW_MESSAGE });
        }
      }
      if (isInvalidSecondFactorCode(problem)) {
        demandCode();
        setError(
          "code",
          { type: "server", message: problem.detail ?? problem.title },
          { shouldFocus: true },
        );
        return;
      }
      if (problem.type === INVALID_CURRENT_PASSWORD) {
        setError(
          "currentPassword",
          { type: "server", message: problem.detail ?? problem.title },
          { shouldFocus: true },
        );
        return;
      }
      onProblem(problem);
    }
  });

  const onSubmit = (event: FormEvent<HTMLFormElement>) => {
    if (submitting.current) {
      event.preventDefault();
      return;
    }
    submitting.current = true;
    // `handleSubmit`'s promise settles after a validation reject too, so releasing the latch here
    // rather than inside the async body also frees a submit that never reached the port.
    return submitMint(event).finally(() => {
      submitting.current = false;
    });
  };

  if (fatal !== null) throw fatal;

  return (
    <form
      onSubmit={onSubmit}
      className="mint-recovery-secret border-border bg-card space-y-4 rounded-lg border p-4"
      data-testid="mint-recovery-secret"
      data-hydrated={hydrated ? "true" : undefined}
      noValidate
    >
      <FormField
        name="currentPassword"
        label={t("password.current")}
        required
        {...fieldError(errors.currentPassword?.message)}
        helper={t("secret.passwordHint")}
      >
        <PasswordInput
          autoComplete="current-password"
          defaultRevealed={false}
          toggleTestId="mint-recovery-secret__current-password-toggle"
          {...register("currentPassword")}
          data-testid="mint-recovery-secret__current-password"
        />
      </FormField>

      {asksForCode ? (
        <SecondFactorCodeField
          {...fieldError(errors.code?.message)}
          testId="mint-recovery-secret__code"
          {...register("code")}
        />
      ) : null}

      <footer className="mint-recovery-secret__footer flex justify-end pt-2">
        <Button
          type="submit"
          size="sm"
          disabled={isSubmitting || !hydrated}
          data-icon={isSubmitting ? "inline-start" : undefined}
          aria-label={t("secret.create")}
          title={t("secret.create")}
          className="w-full sm:w-auto"
          data-testid="mint-recovery-secret__submit"
        >
          {isSubmitting ? (
            <>
              <Spinner className="size-3.5" testId="mint-recovery-secret__submit-spinner" />
              {t("secret.creating")}
            </>
          ) : (
            t("secret.create")
          )}
        </Button>
      </footer>
    </form>
  );
}
