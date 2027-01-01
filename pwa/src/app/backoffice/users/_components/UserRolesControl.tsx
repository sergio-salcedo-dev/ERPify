"use client";

import { useEffectEvent, useLayoutEffect, useState } from "react";
import { useTranslations } from "next-intl";
import { useFieldError } from "@/context/backoffice/user/infrastructure/ui/useFieldError";
import {
  unknownOutcomeWords,
  MutationError,
  serverViolationError,
  languageOfFieldError,
} from "@/components/erpify";
import { container } from "@/context/shared/dependency-injection/infrastructure/Container";
import { ChangeUserRoles } from "@/context/backoffice/user/application/ChangeUserRoles";
import type { User } from "@/context/backoffice/user/domain/User";
import { ALL_ROLES, Role } from "@/context/shared/access/domain/Role";
import { UserStatus } from "@/context/shared/access/domain/UserStatus";
import { Permission } from "@/context/shared/access/domain/Permission";
import { Can } from "@/context/shared/access/infrastructure/ui";
import { useCan } from "@/context/shared/access/application/useCan";
import { useSession } from "@/context/shared/access/application/useSession";
import { HttpError } from "@/context/shared/http-client/domain/HttpError";
import { isOutcomeUnknown } from "@/context/shared/http-client/domain/isOutcomeUnknown";
import type { PasswordProof } from "@/context/shared/access/domain/PasswordProof";
import { HttpStatus } from "@/context/shared/http-client/domain/HttpStatus";
import { toastNotifier } from "@/context/shared/notification/infrastructure/Toast";
import type { ProblemDetails } from "@/context/shared/error/domain/ProblemDetails";
import { useZodForm } from "@/context/shared/validation/infrastructure";
import {
  ChangeUserRolesSchema,
  type ChangeUserRolesFormValues,
} from "@/context/backoffice/user/application/schemas/ChangeUserRolesSchema";
import { useUserLabels } from "../_lib/useUserLabels";
import { isOwnIdentity } from "../_lib/isOwnIdentity";
import {
  CurrentPasswordDialog,
  isRefusedPasswordProof,
} from "@/app/backoffice/_components/CurrentPasswordDialog";
import { ReloadUserButton } from "./ReloadUserButton";

/** `"roles[0]"` / `"roles"` → the base field the violation belongs to. */
function baseField(field: string): string {
  return field.split(/[.[]/)[0];
}

/** In the order of the checkboxes, so ticking one off and on again leaves the form as it was. */
function renderable(roles: readonly Role[]): Role[] {
  return ALL_ROLES.filter((role) => roles.includes(role));
}

function isSameSet(one: readonly Role[], other: readonly Role[]): boolean {
  return renderable(one).join() === renderable(other).join();
}

interface UserRolesControlProps {
  user: User;
  /** Hands the re-granted identity back; the detail decides how it refreshes from there. */
  onChanged: (user: User) => void;
  /** Reads the user again, which is what settles a change whose outcome is unknown. */
  onReload: () => void;
}

/**
 * Role re-grant for a member, gated by `users.changeRoles`. Offered to a suspended or invited one too, whose roles
 * stay editable, and not where an invitation was withdrawn: the roles are the membership's, and there is none. The checkboxes
 * carry the COMPLETE target set (never a delta), pre-checked from the identity's current roles, so re-saving the
 * same set is a legitimate no-op. A 422 maps onto the `roles` field; every other failure (403 / 409 last-admin /
 * 429 spent proof budget) surfaces in the persistent {@link MutationError}.
 *
 * Saving is a two-step act: the form validates the set, then {@link CurrentPasswordDialog} collects the
 * operator's own password, which travels with the write — re-granting authority is not something a borrowed
 * session may do alone. A wrong password stays on that dialog's field and keeps it open.
 *
 * The detail reads the user again while this stays on screen. Ticks over the same roles survive that. Once the roles
 * of the server are others the form starts again from them, and says so if it had anything unsaved: the set replaces
 * the whole, so one built on the old roles would give back what somebody else has just taken away.
 *
 * On the operator's own identity it offers no form: the API refuses a self-targeted change outright, so the
 * section states that another administrator makes it instead of presenting checkboxes that can only fail.
 */
export function UserRolesControl({ user, onChanged, onReload }: Readonly<UserRolesControlProps>) {
  const t = useTranslations("users");
  const labels = useUserLabels();
  const fieldError = useFieldError();
  const [problem, setProblem] = useState<ProblemDetails | null>(null);
  // The validated target set waits here while the operator proves who they are in the dialog.
  const [pendingRoles, setPendingRoles] = useState<Role[] | null>(null);
  const [hasRestarted, setHasRestarted] = useState(false);
  const { session } = useSession();

  // Roles this build's vocabulary does not know get no checkbox, and the form's schema would reject them
  // anyway, so they stay out of the form entirely and are re-attached on submit. A PWA deployed behind the
  // API must never strip a grant it merely cannot draw.
  // Minting an administrator is a capability of its own, distinct from being allowed to edit roles at all —
  // the same split the invite form applies, and the API enforces it on this endpoint too. A role the identity
  // already holds stays offered, so a caller without the capability can still edit the rest of the set without
  // silently stripping an ADMIN they cannot re-grant.
  const mayGrantAdmin = useCan(Permission.USERS_GRANT_ADMIN);
  const offeredRoles =
    mayGrantAdmin || user.roles.includes(Role.ADMIN)
      ? ALL_ROLES
      : ALL_ROLES.filter((role) => role !== Role.ADMIN);
  const renderableRoles = renderable(user.roles);
  const unrenderableRoles = user.roles.filter((role) => !ALL_ROLES.includes(role));

  const {
    register,
    handleSubmit,
    setError,
    reset,
    getValues,
    formState: { errors, isSubmitting, isDirty, defaultValues },
  } = useZodForm<ChangeUserRolesFormValues>(ChangeUserRolesSchema, {
    defaultValues: { roles: renderableRoles },
  });

  const followServer = useEffectEvent(() => {
    setProblem(null);
    const startedFrom = (defaultValues?.roles ?? []).filter((role) => role !== undefined);
    if (isSameSet(startedFrom, renderableRoles)) return;
    const hasUnsaved = isDirty || pendingRoles !== null;
    setHasRestarted(hasUnsaved && !isSameSet(getValues("roles"), renderableRoles));
    setPendingRoles(null);
    reset({ roles: renderableRoles });
  });
  // Before the paint, so that the old set is never on screen, nor within reach, beside the new user.
  // An effect, because the form keeps its values outside of the render.
  // eslint-disable-next-line react-hooks/set-state-in-effect
  useLayoutEffect(() => followServer(), [user]);

  const handleHttpError = (err: HttpError) => {
    const rolesViolation = err.problem.violations?.find(
      (violation) => baseField(violation.field) === "roles",
    );
    if (err.problem.status !== HttpStatus.UNPROCESSABLE_ENTITY || !rolesViolation) {
      setProblem(err.problem);
      return;
    }
    // Map the server-side violation onto the same RHF errors object client validation
    // populates, so both surface via `errors.roles?.message` with no parallel channel.
    setError("roles", serverViolationError(rolesViolation));
    setProblem(null);
  };

  const onSubmit = handleSubmit((values) => {
    setHasRestarted(false);
    setPendingRoles(values.roles);
  });

  // A refused proof (a wrong password, a missing or refused code) is the dialog's to show on its field, so it is handed back; every other failure
  // is surfaced here and the dialog closes behind it.
  const confirm = async (proof: PasswordProof): Promise<void> => {
    if (pendingRoles === null) return;
    try {
      const useCase = container.get<ChangeUserRoles>("BackOfficeChangeUserRoles");
      const updated = await useCase.run(user.id, [...pendingRoles, ...unrenderableRoles], proof);
      setProblem(null);
      reset({ roles: renderable(updated.roles) });
      toastNotifier.success(t("roles.done"), {
        description: updated.roles.map((role) => labels.role(role).text).join(", "),
      });
      onChanged(updated);
    } catch (err) {
      if (!(err instanceof HttpError)) throw err;
      if (isRefusedPasswordProof(err)) throw err;
      handleHttpError(err);
    }
  };

  if (user.status === UserStatus.REVOKED) {
    return null;
  }

  if (isOwnIdentity(session, user.id)) {
    return (
      <Can permission={Permission.USERS_CHANGE_ROLES}>
        <section className="user-roles border-border space-y-1 rounded-md border p-4">
          <h2 className="text-foreground text-base font-semibold">{t("field.roles")}</h2>
          <p className="text-muted-foreground text-sm" data-testid="user-roles__self">
            {t("roles.self")}
          </p>
        </section>
      </Can>
    );
  }

  const rolesError = fieldError(errors.roles);

  return (
    <Can permission={Permission.USERS_CHANGE_ROLES}>
      {/* The dialog is a sibling of the form, not a child: React bubbles a portalled submit through the
          component tree, so the dialog's own form would otherwise submit this one too. */}
      <form
        onSubmit={onSubmit}
        className="user-roles border-border space-y-3 rounded-md border p-4"
        data-testid="user-roles"
        noValidate
      >
        <div className="space-y-1">
          <h2 className="text-foreground text-base font-semibold">{t("field.roles")}</h2>
          <p className="text-muted-foreground text-sm">{t("roles.purpose")}</p>
        </div>

        {problem ? (
          <MutationError
            problem={problem}
            words={unknownOutcomeWords(problem, {
              title: t("roles.unknown"),
              detail: t("roles.unknownDetail"),
            })}
            action={
              isOutcomeUnknown(problem) ? (
                <ReloadUserButton onReload={onReload} testId="user-roles__reload" />
              ) : undefined
            }
            onDismiss={() => setProblem(null)}
            testId="user-roles__error"
          />
        ) : null}

        {hasRestarted ? (
          <p
            role="alert"
            className="user-roles__restarted border-warning/40 bg-warning/10 text-foreground rounded-md border p-3 text-sm"
            data-testid="user-roles__restarted"
          >
            {t("roles.restarted")}
          </p>
        ) : null}

        <fieldset
          className="user-roles__roles space-y-2"
          aria-describedby={errors.roles ? "user-roles__field-error" : undefined}
        >
          <legend className="text-foreground text-sm font-medium">
            {t("field.roles")} <span className="text-destructive">*</span>
          </legend>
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
                  disabled={isSubmitting}
                  className="border-input size-4 rounded"
                  data-testid={`user-roles__role-${role}`}
                />
                {labels.role(role).text}
              </label>
            ))}
          </div>
          {errors.roles ? (
            <p
              id="user-roles__field-error"
              lang={rolesError && languageOfFieldError(rolesError)}
              role="alert"
              className="text-destructive text-sm"
              data-testid="user-roles__field-error"
            >
              {rolesError?.message}
            </p>
          ) : null}
        </fieldset>

        <button
          type="submit"
          className="bg-primary text-primary-foreground hover:bg-primary/90 inline-flex h-9 any-pointer-coarse:h-11 items-center justify-center rounded-md px-4 text-sm font-medium disabled:pointer-events-none disabled:opacity-50"
          disabled={isSubmitting}
          title={t("roles.saveHint", { email: user.email })}
          aria-label={t("roles.save")}
          data-testid="user-roles__save"
        >
          {isSubmitting ? t("roles.saving") : t("roles.save")}
        </button>
      </form>
      <CurrentPasswordDialog
        open={pendingRoles !== null}
        onOpenChange={(open) => {
          if (!open) setPendingRoles(null);
        }}
        title={t("roles.proofTitle")}
        description={t("roles.proofBody", { email: user.email })}
        confirmLabel={t("roles.save")}
        testIdPrefix="user-roles"
        onConfirm={confirm}
      />
    </Can>
  );
}
