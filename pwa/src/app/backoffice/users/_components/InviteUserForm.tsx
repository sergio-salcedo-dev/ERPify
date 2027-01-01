"use client";

import { useCallback, useRef, useState, useSyncExternalStore, type FormEvent } from "react";
import Link from "next/link";
import { useRouter } from "next/navigation";
import { useTranslations } from "next-intl";
import { useFieldError } from "@/context/backoffice/user/infrastructure/ui/useFieldError";
import { container } from "@/context/shared/dependency-injection/infrastructure/Container";
import { InviteUser } from "@/context/backoffice/user/application/InviteUser";
import { HttpError } from "@/context/shared/http-client/domain/HttpError";
import { HttpStatus } from "@/context/shared/http-client/domain/HttpStatus";
import type { ProblemDetails } from "@/context/shared/error/domain/ProblemDetails";
import { SharedProblemType } from "@/context/shared/error/domain/SharedProblemType";
import { UserProblemType } from "@/context/backoffice/user/domain/UserProblemType";
import { useZodForm } from "@/context/shared/validation/infrastructure";
import {
  InviteUserSchema,
  type InviteUserFormValues,
} from "@/context/backoffice/user/application/schemas/InviteUserSchema";
import { ALL_ROLES, Role } from "@/context/shared/access/domain/Role";
import { Permission } from "@/context/shared/access/domain/Permission";
import { useCan } from "@/context/shared/access/application/useCan";
import {
  FormField,
  MutationError,
  unknownOutcomeWords,
  Spinner,
  serverFieldError,
  serverViolationError,
  languageOfFieldError,
} from "@/components/erpify";
import { toastNotifier } from "@/context/shared/notification/infrastructure/Toast";
import { Button } from "@/components/ui/button";
import { buttonVariants } from "@/components/ui/button-variants";
import { Input } from "@/components/ui/input";
import { PasswordInput } from "@/components/ui/PasswordInput";
import { cn } from "@/components/cn";
import { safeHref } from "@/context/shared/navigation/domain/safeHref";
import { useUserLabels } from "../_lib/useUserLabels";
import { userRoutes } from "../_lib/userRoutes";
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

const INVITE_FIELD_NAMES = ["email", "roles", "currentPassword", "code"] as const;
type InviteFieldName = (typeof INVITE_FIELD_NAMES)[number];

/**
 * A lost uniqueness race carries no `violations` — the API cannot ask which value collided once the
 * failed commit closed its unit of work — so the field-level wording is the client's to write, and the
 * catalogue holds it under this error type. It says
 * "again" rather than "already in use" because the two outcomes differ: the address was free when this
 * request was checked, and a resubmit is what tells the user which of the two it really is.
 */
const EMAIL_TAKEN_IN_FLIGHT = "email-taken-in-flight";

function isInviteFieldName(value: string): value is InviteFieldName {
  return (INVITE_FIELD_NAMES as readonly string[]).includes(value);
}

/** `"roles[0]"` / `"email"` → the base field the violation belongs to. */
function baseField(field: string): string {
  return field.split(/[.[]/)[0];
}

// Stable no-op subscribe: the "has the client hydrated" flag never changes after the hydration commit,
// so `useSyncExternalStore` needs only its server (`false`) vs client (`true`) snapshots to expose it.
const emptySubscribe = () => () => {};

/**
 * Sends the invitation that creates an identity. The ADMIN checkbox is offered only to a session holding
 * `users.grantAdmin`: minting another administrator is a capability of its own, distinct from being allowed to
 * invite at all. The gate is `useCan` rather than a `<Can>` wrapper because the decision is a filter over the
 * role list — one predicate resolved once, before the `.map()` — where `<Can>` would put a guard component
 * inside every checkbox to answer a question that concerns a single role. Hiding is convenience only: an
 * `ADMIN` value submitted anyway is refused by the API, which remains the authorization control.
 *
 * Granting ADMIN also asks for the inviter's own current password, and only then: the field appears with the
 * checkbox, leaves with it (taking the typed value along), and is sent solely when ADMIN is among the roles.
 * Minting an administrator is the one authority a stolen session must not be able to plant on its own.
 */
export function InviteUserForm() {
  const t = useTranslations("users");
  const labels = useUserLabels();
  const fieldError = useFieldError();
  const router = useRouter();
  const [problem, setProblem] = useState<ProblemDetails | null>(null);
  // Set by an invitation that was sent. The form stays busy until the list replaces it: enabled again,
  // the button would take a second click and send the same invitation twice.
  const [sent, setSent] = useState(false);
  const mayGrantAdmin = useCan(Permission.USERS_GRANT_ADMIN);
  const offeredRoles = mayGrantAdmin ? ALL_ROLES : ALL_ROLES.filter((role) => role !== Role.ADMIN);

  // Until React wires the submit handler, a native submit performs a GET that leaks the invitee email
  // into the URL, history and logs. Gating the submit button on hydration stops any submit — click or
  // Enter — from firing that native GET; the mirrored `data-hydrated` also lets automation wait.
  const hydrated = useSyncExternalStore(
    emptySubscribe,
    () => true,
    () => false,
  );

  const { asksForCode, demandCode } = useSecondFactorProof();
  const {
    register,
    handleSubmit,
    setError,
    setValue,
    setFocus,
    watch,
    formState: { errors, isSubmitting },
  } = useZodForm<InviteUserFormValues>(InviteUserSchema, {
    defaultValues: { email: "", roles: [], currentPassword: "", code: "" },
  });

  const isBusy = isSubmitting || sent;
  const selectedRoles = watch("roles");
  const grantsAdmin = Array.isArray(selectedRoles) && selectedRoles.includes(Role.ADMIN);

  const handleHttpError = (err: HttpError) => {
    // A wrong password is a field error, never a denial: the 403 says the proof failed, not that the
    // inviter may not invite.
    if (isInvalidSecondFactorCode(err.problem)) {
      demandCode();
      setError("code", serverFieldError(err.problem), { shouldFocus: true });
      setProblem(null);
      return;
    }
    if (err.problem.type === UserProblemType.INVALID_CURRENT_PASSWORD) {
      setError("currentPassword", serverFieldError(err.problem), { shouldFocus: true });
      setProblem(null);
      return;
    }
    // The conflict is the one failure whose remedy is a plain resubmit, so it earns both surfaces:
    // the field, because the address is what collided, and the persistent surface, which is where
    // the retry action lives.
    if (
      err.problem.status === HttpStatus.CONFLICT &&
      err.problem.type === SharedProblemType.CONCURRENT_UNIQUE_WRITE
    ) {
      setError("email", { type: EMAIL_TAKEN_IN_FLIGHT });
      setProblem(err.problem);
      return;
    }
    if (err.problem.status !== HttpStatus.UNPROCESSABLE_ENTITY || !err.problem.violations) {
      setProblem(err.problem);
      return;
    }
    // Map server-side violations onto the same RHF errors object client validation
    // populates, so both surface via `errors[name]?.message` with no parallel channel.
    let mappedAny = false;
    let unmappedExist = false;
    for (const violation of err.problem.violations) {
      const field = baseField(violation.field);
      if (isInviteFieldName(field)) {
        setError(field, serverViolationError(violation));
        mappedAny = true;
      } else {
        unmappedExist = true;
      }
    }
    if (!mappedAny || unmappedExist) {
      setProblem(err.problem);
      return;
    }
    setProblem(null);
  };

  const focusCode = useCallback(() => setFocus("code"), [setFocus]);
  useFocusCodeWhenAsked(asksForCode, focusCode);

  const submitInvitation = handleSubmit(async (values) => {
    const proven = values.roles.includes(Role.ADMIN);
    if (proven && asksForCode && !values.code?.trim()) {
      setError(
        "code",
        { type: "required", message: SECOND_FACTOR_CODE_REQUIRED_MESSAGE },
        { shouldFocus: true },
      );
      return;
    }
    try {
      const useCase = container.get<InviteUser>("BackOfficeInviteUser");
      // The password (and the inviter's code) is the proof for an ADMIN grant and nothing else: any other
      // invitation leaves it out of the request entirely, whatever was typed before ADMIN was unchecked.
      await useCase.run(
        proven
          ? {
              email: values.email,
              roles: values.roles,
              currentPassword: values.currentPassword,
              ...(asksForCode ? { code: values.code?.trim() } : {}),
            }
          : { email: values.email, roles: values.roles },
      );
      setProblem(null);
      setSent(true);
      toastNotifier.success(t("invite.sent"), { description: values.email });
      router.push(safeHref(userRoutes.list));
      router.refresh();
    } catch (err) {
      if (!(err instanceof HttpError)) throw err;
      // A code that reached the server is spent or counted: the field is emptied so it is never resent, and a
      // failure that was not the code's says so on the field.
      if (proven && asksForCode) {
        setValue("code", "");
        if (!isInvalidSecondFactorCode(err.problem)) {
          setError("code", { type: "server", message: SECOND_FACTOR_CODE_RENEW_MESSAGE });
        }
      }
      handleHttpError(err);
    }
  });

  // In-flight latch: `disabled` lands on the next React commit, so holding Enter in a field (or the retry
  // action) presents the same ADMIN password twice, and each attempt spends a unit of the per-identity
  // proof budget that is the only ceiling on guessing it from a live session.
  const submitting = useRef(false);
  const onSubmit = (event?: FormEvent<HTMLFormElement>) => {
    if (submitting.current) {
      event?.preventDefault();
      return;
    }
    submitting.current = true;
    // `handleSubmit` settles after a validation reject too, so releasing here rather than inside the async
    // body also frees a submit that never reached the use case.
    return submitInvitation(event).finally(() => {
      submitting.current = false;
    });
  };

  // Typed recovery in the persistent error surface, keyed off the problem type. Only the lost race
  // has an action the user can take from here; every other type carries none, so the surface stays
  // an explanation rather than offering a button that cannot help.
  const recoveryAction =
    problem?.type === SharedProblemType.CONCURRENT_UNIQUE_WRITE ? (
      <Button
        type="button"
        variant="outline"
        size="sm"
        disabled={isBusy}
        onClick={() => {
          // Fire-and-forget: the submit handler resolves every outcome internally.
          onSubmit();
        }}
        aria-label={t("invite.retry")}
        title={t("invite.retryHint")}
        data-testid="invite-user-form__conflict-retry"
      >
        {t("invite.retry")}
      </Button>
    ) : undefined;

  const emailError =
    errors.email?.type === EMAIL_TAKEN_IN_FLIGHT
      ? t("invite.emailTaken")
      : fieldError(errors.email);
  const rolesError = fieldError(errors.roles);

  return (
    <form
      onSubmit={onSubmit}
      className="invite-user-form border-border bg-card space-y-4 rounded-lg border p-4"
      data-testid="invite-user-form"
      data-hydrated={hydrated ? "true" : undefined}
      noValidate
    >
      {problem ? (
        <MutationError
          problem={problem}
          words={unknownOutcomeWords(problem, {
            title: t("invite.unknown"),
            detail: t("invite.unknownDetail"),
          })}
          onDismiss={() => setProblem(null)}
          action={recoveryAction}
          testId="invite-user-form__mutation-error"
        />
      ) : null}

      <FormField
        name="email"
        label={t("field.email")}
        required
        error={emailError}
        helper={t("invite.emailHint")}
      >
        <Input
          {...register("email")}
          type="email"
          autoComplete="off"
          // Dedicated invite route: the form is the whole page, so the first field is where the
          // user was already going. The route names itself through `metadata`, which is what
          // keeps the surface from being anonymous — but that naming does not precede the
          // focus, and the claim that it does would be wrong: `autoFocus` lands in the commit
          // phase while Next's route announcer is a passive effect, and on a direct load the
          // announcer stays silent by design. There is no edit counterpart to exclude.
          // eslint-disable-next-line jsx-a11y/no-autofocus
          autoFocus
          data-testid="invite-user-form__email"
        />
      </FormField>

      <fieldset
        className="invite-user-form__roles space-y-2"
        aria-describedby={errors.roles ? "invite-user-form__roles-error" : undefined}
      >
        <legend className="text-foreground text-sm font-medium">
          {t("field.roles")} <span className="text-destructive">*</span>
        </legend>
        <p className="text-muted-foreground text-xs">{t("invite.rolesHint")}</p>
        <div className="grid gap-2 sm:grid-cols-2">
          {offeredRoles.map((role) => (
            <label
              key={role}
              className="border-border hover:bg-accent flex items-center gap-2 rounded-md border p-2 any-pointer-coarse:min-h-11 text-sm"
            >
              <input
                type="checkbox"
                value={role}
                {...register("roles")}
                className="border-input size-4 rounded"
                data-testid={`invite-user-form__role-${role}`}
              />
              {labels.role(role).text}
            </label>
          ))}
        </div>
        {errors.roles ? (
          <p
            id="invite-user-form__roles-error"
            lang={rolesError && languageOfFieldError(rolesError)}
            role="alert"
            className="text-destructive text-sm"
            data-testid="invite-user-form__roles-error"
          >
            {rolesError?.message}
          </p>
        ) : null}
      </fieldset>

      {grantsAdmin ? (
        <FormField
          name="currentPassword"
          label={t("invite.password")}
          required
          error={fieldError(errors.currentPassword)}
          helper={t("invite.passwordHint")}
        >
          <PasswordInput
            autoComplete="current-password"
            defaultRevealed={false}
            toggleTestId="invite-user-form__current-password-toggle"
            {...register("currentPassword", { shouldUnregister: true })}
            data-testid="invite-user-form__current-password"
          />
        </FormField>
      ) : null}

      {grantsAdmin && asksForCode ? (
        <SecondFactorCodeField
          error={fieldError(errors.code)}
          helper={t("invite.codeHint")}
          testId="invite-user-form__code"
          {...register("code", { shouldUnregister: true })}
        />
      ) : null}

      <footer className="invite-user-form__footer flex flex-col-reverse items-stretch gap-2 pt-2 sm:flex-row sm:items-center sm:justify-end">
        <Link
          href={safeHref(userRoutes.list)}
          aria-disabled={isBusy || undefined}
          aria-label={t("invite.cancelLabel")}
          title={t("invite.cancelLabel")}
          tabIndex={isBusy ? -1 : undefined}
          onClick={(event) => {
            if (isBusy) event.preventDefault();
          }}
          className={cn(
            buttonVariants({ variant: "ghost", size: "sm" }),
            "w-full sm:w-auto",
            isBusy && "pointer-events-none opacity-50",
          )}
        >
          {t("invite.cancel")}
        </Link>
        <Button
          type="submit"
          size="sm"
          disabled={isBusy || !hydrated}
          data-icon={isBusy ? "inline-start" : undefined}
          aria-label={t("invite.submit")}
          title={t("invite.submit")}
          className="w-full sm:w-auto"
          data-testid="invite-user-form__submit"
        >
          {isBusy ? (
            <>
              <Spinner className="size-3.5" testId="invite-user-form__submit-spinner" />
              {t("invite.sending")}
            </>
          ) : (
            t("invite.submit")
          )}
        </Button>
      </footer>
    </form>
  );
}
