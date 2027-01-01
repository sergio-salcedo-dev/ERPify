"use client";

import { useState } from "react";
import { useTranslations } from "next-intl";
import { unknownOutcomeWords, MutationError } from "@/components/erpify";
import { container } from "@/context/shared/dependency-injection/infrastructure/Container";
import { ChangeUserStatus } from "@/context/backoffice/user/application/ChangeUserStatus";
import type { UserStatusTransition } from "@/context/backoffice/user/domain/ChangeUserStatusRepository";
import type { User } from "@/context/backoffice/user/domain/User";
import { UserStatus } from "@/context/shared/access/domain/UserStatus";
import { Permission } from "@/context/shared/access/domain/Permission";
import { Can } from "@/context/shared/access/infrastructure/ui";
import { useSession } from "@/context/shared/access/application/useSession";
import { HttpError } from "@/context/shared/http-client/domain/HttpError";
import { isOutcomeUnknown } from "@/context/shared/http-client/domain/isOutcomeUnknown";
import type { PasswordProof } from "@/context/shared/access/domain/PasswordProof";
import { toastNotifier } from "@/context/shared/notification/infrastructure/Toast";
import type { ProblemDetails } from "@/context/shared/error/domain/ProblemDetails";
import { isOwnIdentity } from "../_lib/isOwnIdentity";
import { useUserLabels } from "../_lib/useUserLabels";
import {
  CurrentPasswordDialog,
  isRefusedPasswordProof,
} from "@/app/backoffice/_components/CurrentPasswordDialog";
import { ReloadUserButton } from "./ReloadUserButton";

/** The one status each may be moved to from here: a member is suspended and reinstated, and nothing else. */
const TRANSITIONS: Partial<Record<UserStatus, UserStatusTransition>> = {
  [UserStatus.ACTIVE]: UserStatus.SUSPENDED,
  [UserStatus.SUSPENDED]: UserStatus.ACTIVE,
};

interface UserStatusControlProps {
  user: User;
  /** Hands the freshly transitioned identity back so the detail reflects the new status in place. */
  onChanged: (user: User) => void;
  /** Reads the user again, which is what settles a change whose outcome is unknown. */
  onReload: () => void;
}

/**
 * Status transition of a member, gated by `users.changeStatus`. Offered for an active and for a suspended one, each
 * with its own target ({@link TRANSITIONS}); nobody else has a transition an administrator can make. A failure (403 /
 * 409 last-admin / 409 illegal transition / 422 / 429 spent proof budget) surfaces in the persistent {@link MutationError}, mirroring the bank-account status control.
 *
 * The button does not send anything: it opens {@link CurrentPasswordDialog}, because letting somebody in or out
 * is not something a borrowed session may do alone. The operator's own password travels with the write; a wrong
 * one stays on the dialog's field and keeps it open.
 *
 * On the operator's own identity it offers no control either: the API refuses a self-targeted transition, so
 * the section says another administrator makes it.
 */
export function UserStatusControl({ user, onChanged, onReload }: Readonly<UserStatusControlProps>) {
  const t = useTranslations("users");
  const labels = useUserLabels();
  const [problem, setProblem] = useState<ProblemDetails | null>(null);
  const [confirming, setConfirming] = useState(false);
  // What the open dialog asked: the person may change underneath, and the answer is to what it said.
  const [asked, setAsked] = useState<UserStatusTransition | null>(null);
  const { session } = useSession();

  // A new read of the user is newer than whatever was refused about the one before.
  const [seen, setSeen] = useState(user);
  if (seen !== user) {
    setSeen(user);
    setProblem(null);
  }

  const target = TRANSITIONS[user.status];

  if (target === undefined) {
    return null;
  }

  const confirmed = asked ?? target;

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
      const updated = await useCase.run(user.id, confirmed, proof);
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

  /** Exhaustive over the targets, so no transition is left without its words. */
  const words: Record<UserStatusTransition, { name: string; title: string; body: string }> = {
    [UserStatus.ACTIVE]: {
      name: t("transition.reinstate.name"),
      title: t("transition.reinstate.title"),
      body: t("transition.reinstate.body", { email: user.email }),
    },
    [UserStatus.SUSPENDED]: {
      name: t("transition.suspend.name"),
      title: t("transition.suspend.title"),
      body: t("transition.suspend.body", { email: user.email }),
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
            words={unknownOutcomeWords(problem, {
              title: t("transition.unknown"),
              detail: t("transition.unknownDetail"),
            })}
            action={
              isOutcomeUnknown(problem) ? (
                <ReloadUserButton onReload={onReload} testId="user-status__reload" />
              ) : undefined
            }
            onDismiss={() => setProblem(null)}
            testId="user-status__error"
          />
        ) : null}

        <button
          type="button"
          className="bg-primary text-primary-foreground hover:bg-primary/90 inline-flex h-9 any-pointer-coarse:h-11 items-center justify-center rounded-md px-4 text-sm font-medium disabled:pointer-events-none disabled:opacity-50"
          onClick={() => {
            setAsked(target);
            setConfirming(true);
          }}
          title={t("transition.hint", { email: user.email })}
          aria-label={words[target].name}
          data-testid="user-status__save"
        >
          {words[target].name}
        </button>
      </section>
      <CurrentPasswordDialog
        open={confirming}
        onOpenChange={setConfirming}
        title={words[confirmed].title}
        description={words[confirmed].body}
        confirmLabel={words[confirmed].name}
        testIdPrefix="user-status"
        onConfirm={confirm}
      />
    </Can>
  );
}
