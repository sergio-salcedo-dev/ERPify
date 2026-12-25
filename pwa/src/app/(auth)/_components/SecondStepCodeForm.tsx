"use client";

import { type FormEvent, type ReactNode, useId, useRef } from "react";
import { useZodForm } from "@/context/shared/validation/infrastructure";
import {
  SecondStepCodeSchema,
  type SecondStepCodeFormValues,
} from "@/context/backoffice/user/application/schemas/auth/secondFactorCode";
import { SecondFactorCodeField } from "@/context/shared/access/infrastructure/ui/SecondFactorCodeField";
import { Button } from "@/components/ui/button";

/** Shown when the code was refused. The API answers a refused code exactly as a wrong password, so nothing finer is
 * known: the copy names what a person can act on (the code moves on every 30 seconds, each works once). */
const REFUSED_MESSAGE =
  "That code was not accepted. Enter the code your authenticator app shows now — each one works once — or use one of your recovery codes.";

const RATE_LIMITED_MESSAGE =
  "Too many attempts. Wait a few minutes, then enter a new code from your authenticator app or a recovery code.";

const REQUEST_FAILED_MESSAGE =
  "Something went wrong. Enter a new code and try again — each one works once.";

interface SecondStepCodeFormProps {
  /** The owner's testid surface; every testid here is `<prefix>__<element>`. */
  testIdPrefix: string;
  /** Why a code is being asked for, in the flow's own words. */
  description: ReactNode;
  /** The submit's visible text and accessible name. */
  submitLabel: string;
  /** The last code was refused: shown until the next submit. */
  refused: boolean;
  /** The last attempt was refused by a budget: the code was not looked at, and waiting is the remedy. */
  rateLimited: boolean;
  /** The last attempt failed in transit or at the server: retryable, with a new code. */
  requestFailed: boolean;
  /**
   * Repeats the owner's request with the code. The owner holds the credential the code follows, in its own state, and
   * reports the outcome through its props; this form holds only the code.
   */
  onSubmit: (code: string) => Promise<void>;
  /** Leaves the step, discarding the credential the owner holds. */
  onCancel: () => void;
  cancelLabel: string;
}

/**
 * The second step of a flow that presents a credential — the sign-in, a password reset, a recovery-secret redemption —
 * for an identity holding an enabled second factor. The API keeps nothing about a half-finished sign-in: it answered
 * `second-factor-required` to the credential, and the owner sends the SAME request again with the code typed here.
 *
 * The step takes the focus on arrival (its own heading is the page's), and the field is the code alone: an
 * authenticator code or a recovery code, one field for both, because the API tells them apart by their shape. The
 * field is emptied after every answer, because a code that reached the server is spent or counted and resending it
 * would be refused as a replay.
 */
export function SecondStepCodeForm({
  testIdPrefix,
  description,
  submitLabel,
  refused,
  rateLimited,
  requestFailed,
  onSubmit,
  onCancel,
  cancelLabel,
}: Readonly<SecondStepCodeFormProps>) {
  const descriptionId = useId();
  // In-flight latch: pressing Enter twice before the button greys out would present the same code twice, and the
  // second presentation is a replay the API refuses — spending a unit of the code budget and a refusal on the factor.
  const submitting = useRef(false);
  const {
    register,
    handleSubmit,
    setValue,
    setFocus,
    formState: { errors, isSubmitting },
  } = useZodForm<SecondStepCodeFormValues>(SecondStepCodeSchema, { defaultValues: { code: "" } });

  const submitCode = handleSubmit(async ({ code }) => {
    await onSubmit(code);
    setValue("code", "");
    setFocus("code");
  });

  const submit = (event: FormEvent<HTMLFormElement>) => {
    if (submitting.current) {
      event.preventDefault();
      return;
    }
    submitting.current = true;
    return submitCode(event).finally(() => {
      submitting.current = false;
    });
  };

  const testId = (element: string): string => `${testIdPrefix}__${element}`;

  return (
    <form
      onSubmit={submit}
      className="space-y-4"
      noValidate
      aria-describedby={descriptionId}
      data-testid={testId("second-step")}
    >
      <h1 lang="en" className="text-foreground text-xl font-semibold">
        Two-step verification
      </h1>
      <p id={descriptionId} className="text-muted-foreground text-sm">
        {description}
      </p>
      {refused ? (
        <p
          role="alert"
          lang="en"
          className="text-danger-strong text-sm"
          data-testid={testId("code-refused")}
        >
          {REFUSED_MESSAGE}
        </p>
      ) : null}
      {rateLimited ? (
        <p
          role="alert"
          lang="en"
          className="text-warning-strong text-sm"
          data-testid={testId("code-rate-limited")}
        >
          {RATE_LIMITED_MESSAGE}
        </p>
      ) : null}
      {requestFailed ? (
        <p
          role="alert"
          lang="en"
          className="text-danger-strong text-sm"
          data-testid={testId("second-step-error")}
        >
          {REQUEST_FAILED_MESSAGE}
        </p>
      ) : null}
      <SecondFactorCodeField
        // The step exists to collect this one value and replaces the form the user just submitted, so it takes the focus.
        // eslint-disable-next-line jsx-a11y/no-autofocus
        autoFocus
        error={errors.code?.message}
        testId={testId("code")}
        {...register("code")}
      />
      <div className="flex flex-col gap-2 sm:flex-row-reverse">
        <Button
          type="submit"
          disabled={isSubmitting}
          className="w-full sm:w-auto"
          aria-label={submitLabel}
          title={submitLabel}
          data-testid={testId("code-submit")}
        >
          {submitLabel}
        </Button>
        <Button
          type="button"
          variant="ghost"
          disabled={isSubmitting}
          className="w-full sm:w-auto"
          onClick={onCancel}
          aria-label={cancelLabel}
          title={cancelLabel}
          data-testid={testId("code-cancel")}
        >
          {cancelLabel}
        </Button>
      </div>
    </form>
  );
}
