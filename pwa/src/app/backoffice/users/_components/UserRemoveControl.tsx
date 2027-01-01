"use client";

import { useTranslations } from "next-intl";
import { SLOT } from "@/components/erpify";
import { container } from "@/context/shared/dependency-injection/infrastructure/Container";
import { RemoveUserFromOrganization } from "@/context/backoffice/user/application/RemoveUserFromOrganization";
import type { User } from "@/context/backoffice/user/domain/User";
import { UserStatus } from "@/context/shared/access/domain/UserStatus";
import { IrreversibleUserActControl } from "./IrreversibleUserActControl";

interface UserRemoveControlProps {
  user: User;
  onDone: () => void;
}

/**
 * Takes a person out of this organization, and erases their account when no other one has them. Which of the two it
 * will be cannot be shown: it would tell the operator that the person works elsewhere, and the API answers the same
 * in both cases. So the words state the rule, before the act and after it.
 *
 * It offers nothing on a pending row: nobody has joined yet, and withdrawing the invitation is the act for that.
 */
export function UserRemoveControl({ user, onDone }: Readonly<UserRemoveControlProps>) {
  const t = useTranslations("users");

  if (user.status === UserStatus.INVITED) return null;

  return (
    <IrreversibleUserActControl
      act="remove"
      words={{
        title: t("remove.title"),
        self: t("remove.self"),
        purpose: t("remove.purpose"),
        action: t("remove.action"),
        actionHint: t("remove.actionHint", { email: user.email }),
        question: t("remove.question"),
        consequence: t("remove.consequence", { email: SLOT }),
        type: t("remove.type", { email: SLOT }),
        cancel: t("remove.cancel"),
        cancelLabel: t("remove.cancelLabel"),
        continue: t("remove.continue"),
        continueLabel: t("remove.continueLabel"),
        continueHint: t("remove.continueHint", { email: user.email }),
        proofTitle: t("remove.proofTitle"),
        proofBody: t("remove.proofBody", { email: user.email }),
        confirm: t("remove.confirm"),
        done: t("remove.done"),
        failed: t("remove.failed"),
        unknown: t("remove.unknown"),
        unknownDetail: t("remove.unknownDetail"),
        back: t("back"),
      }}
      user={user}
      onDone={onDone}
      run={(id, proof) =>
        container
          .get<RemoveUserFromOrganization>("BackOfficeRemoveUserFromOrganization")
          .run(id, proof)
      }
    />
  );
}
