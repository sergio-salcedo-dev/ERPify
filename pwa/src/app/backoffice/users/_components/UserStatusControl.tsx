"use client";

import { useState } from "react";
import { useTranslations } from "next-intl";
import { MutationError } from "@/components/erpify";
import { container } from "@/context/shared/dependency-injection/infrastructure/Container";
import { ChangeUserStatus } from "@/context/backoffice/user/application/ChangeUserStatus";
import type { UserStatusTransition } from "@/context/backoffice/user/domain/ChangeUserStatusRepository";
import type { User } from "@/context/backoffice/user/domain/User";
import { UserStatus } from "@/context/shared/access/domain/UserStatus";
import { Permission } from "@/context/shared/access/domain/Permission";
import { Can } from "@/context/shared/access/infrastructure/ui";
import { useSession } from "@/context/shared/access/application/useSession";
import { HttpError } from "@/context/shared/http-client/domain/HttpError";
import type { PasswordProof } from "@/context/shared/access/domain/PasswordProof";
import { toastNotifier } from "@/context/shared/notification/infrastructure/Toast";
import type { ProblemDetails } from "@/context/shared/error/domain/ProblemDetails";
import { isOwnIdentity } from "../_lib/isOwnIdentity";
import { useUserLabels } from "../_lib/useUserLabels";
import {
  CurrentPasswordDialog,
  isRefusedPasswordProof,
} from "@/app/backoffice/_components/CurrentPasswordDialog";

/** The two legal transitions out of ACTIVE — the identity lifecycle is unidirectional, so there is no reinstate. */
const TRANSITIONS: readonly UserStatusTransition[] = [UserStatus.SUSPENDED, UserStatus.DEACTIVATED];

const SELECT_CLASS =
  "border-border bg-background text-foreground focus-visible:ring-ring h-9 any-pointer-coarse:h-11 w-full rounded-md border px-2 text-sm focus-visible:ring-2 focus-visible:outline-none sm:w-56";

interface UserStatusControlProps {
  user: User;
  /** Hands the freshly transitioned identity back so the detail reflects the new status in place. */
  onChanged: (user: User) => void;
}

/**
 * Lifecycle status transition for an identity, gated by `users.changeStatus`. Offered only for an ACTIVE
 * identity — the transition is unidirectional (no reinstate), so a suspended/deactivated user shows no
 * control. A failure (403 / 409 last-admin / 409 illegal transition / 422 / 429 spent proof budget) surfaces in
 * the persistent {@link MutationError}, mirroring the bank-account status control.
 *
 * The button does not send anything: it opens {@link CurrentPasswordDialog}, because retiring another identity
 * is not something a borrowed session may do alone. The operator's own password travels with the write; a wrong
 * one stays on the dialog's field and keeps it open.
 *
 * On the operator's own identity it offers no control either: the API refuses a self-targeted transition, so
 * the section says another administrator makes it.
 */
export function UserStatusControl({ user, onChanged }: Readonly<UserStatusControlProps>) {
  const t = useTranslations("users");
  const labels = useUserLabels();
  const [selected, setSelected] = useState<UserStatusTransition>(UserStatus.SUSPENDED);
  const [problem, setProblem] = useState<ProblemDetails | null>(null);
  const [confirming, setConfirming] = useState(false);
  const { session } = useSession();

  if (user.status !== UserStatus.ACTIVE) {
    return null;
  }

  if (isOwnIdentity(session, user.id)) {
    return (
      <Can permission={Permission.USERS_CHANGE_STATUS}>
        <section className="user-status border-border space-y-1 rounded-md border p-4">
          <h2 className="text-foreground text-base font-semibold">{t("field.status")}</h2>
          <p className="text-muted-foreground text-sm" data-testid="user-status__self">
            {t("transition.self")}
          </p>
        </section>
      </Can>
    );
  }

  // A refused proof (a wrong password, a missing or refused code) is the dialog's to show on its field, so it is handed back; every other failure
  // is surfaced here and the dialog closes behind it.
  const confirm = async (proof: PasswordProof): Promise<void> => {
    try {
      const useCase = container.get<ChangeUserStatus>("BackOfficeChangeUserStatus");
      const updated = await useCase.run(user.id, selected, proof);
      setProblem(null);
      toastNotifier.success(t("transition.done"), {
        description: labels.status(updated.status).text,
      });
      onChanged(updated);
    } catch (err) {
      if (!(err instanceof HttpError)) throw err;
      if (isRefusedPasswordProof(err)) throw err;
      setProblem(err.problem);
    }
  };

  /** Exhaustive over the targets, so no selectable transition is left without its words. */
  const words: Record<UserStatusTransition, { name: string; title: string; body: string }> = {
    [UserStatus.SUSPENDED]: {
      name: t("transition.suspend.name"),
      title: t("transition.suspend.title"),
      body: t("transition.suspend.body", { email: user.email }),
    },
    [UserStatus.DEACTIVATED]: {
      name: t("transition.deactivate.name"),
      title: t("transition.deactivate.title"),
      body: t("transition.deactivate.body", { email: user.email }),
    },
  };

  return (
    <Can permission={Permission.USERS_CHANGE_STATUS}>
      <section
        className="user-status border-border space-y-3 rounded-md border p-4"
        data-testid="user-status"
      >
        <div className="space-y-1">
          <h2 className="text-foreground text-base font-semibold">{t("field.status")}</h2>
          <p className="text-muted-foreground text-sm">{t("transition.purpose")}</p>
        </div>

        {problem ? (
          <MutationError
            problem={problem}
            onDismiss={() => setProblem(null)}
            testId="user-status__error"
          />
        ) : null}

        <div className="flex flex-col gap-2 sm:flex-row sm:items-center">
          <label htmlFor="user-status__select" className="sr-only">
            {t("transition.label")}
          </label>
          <select
            id="user-status__select"
            className={SELECT_CLASS}
            value={selected}
            onChange={(event) => setSelected(event.target.value as UserStatusTransition)}
            data-testid="user-status__select"
          >
            {TRANSITIONS.map((transition) => (
              <option key={transition} value={transition}>
                {words[transition].name}
              </option>
            ))}
          </select>
          <button
            type="button"
            className="bg-primary text-primary-foreground hover:bg-primary/90 inline-flex h-9 any-pointer-coarse:h-11 items-center justify-center rounded-md px-4 text-sm font-medium disabled:pointer-events-none disabled:opacity-50"
            onClick={() => setConfirming(true)}
            title={t("transition.saveHint", { email: user.email })}
            aria-label={t("transition.save")}
            data-testid="user-status__save"
          >
            {t("transition.save")}
          </button>
        </div>
      </section>
      <CurrentPasswordDialog
        open={confirming}
        onOpenChange={setConfirming}
        title={words[selected].title}
        description={words[selected].body}
        confirmLabel={t("transition.save")}
        testIdPrefix="user-status"
        onConfirm={confirm}
      />
    </Can>
  );
}
