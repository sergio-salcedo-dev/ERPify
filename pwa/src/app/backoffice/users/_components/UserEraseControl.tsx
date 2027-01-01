"use client";

import { useTranslations } from "next-intl";
import { SLOT } from "@/components/erpify";
import { container } from "@/context/shared/dependency-injection/infrastructure/Container";
import { FulfilIdentityErasure } from "@/context/backoffice/user/application/FulfilIdentityErasure";
import type { User } from "@/context/backoffice/user/domain/User";
import { UserStatus } from "@/context/shared/access/domain/UserStatus";
import { IrreversibleUserActControl } from "./IrreversibleUserActControl";

interface UserEraseControlProps {
  user: User;
  onDone: () => void;
}

/**
 * GDPR erasure of the whole account. The API refuses it for somebody another organization has too.
 *
 * Of a pending row it says what goes: the invitation of this organization, and no account. The register does not say
 * whether the address has one.
 */
export function UserEraseControl({ user, onDone }: Readonly<UserEraseControlProps>) {
  const t = useTranslations("users");
  const pending = user.status === UserStatus.INVITED;
  const email = user.email;

  return (
    <IrreversibleUserActControl
      act="erase"
      words={{
        title: t("erase.title"),
        self: t("erase.self"),
        purpose: pending ? t("erase.invitation.purpose") : t("erase.purpose"),
        action: t("erase.action"),
        actionHint: t("erase.actionHint", { email }),
        question: pending ? t("erase.invitation.question") : t("erase.question"),
        consequence: pending
          ? t("erase.invitation.consequence", { email: SLOT })
          : t("erase.consequence", { email: SLOT }),
        type: t("erase.type", { email: SLOT }),
        cancel: t("erase.cancel"),
        cancelLabel: t("erase.cancelLabel"),
        continue: t("erase.continue"),
        continueLabel: t("erase.continueLabel"),
        continueHint: t("erase.continueHint", { email }),
        proofTitle: t("erase.proofTitle"),
        proofBody: pending
          ? t("erase.invitation.proofBody", { email })
          : t("erase.proofBody", { email }),
        confirm: t("erase.confirm"),
        done: pending ? t("erase.invitation.done") : t("erase.done"),
        failed: t("erase.failed"),
        unknown: pending ? t("erase.invitation.unknown") : t("erase.unknown"),
        unknownDetail: pending ? t("erase.invitation.unknownDetail") : t("erase.unknownDetail"),
        back: t("back"),
      }}
      user={user}
      onDone={onDone}
      run={(id, proof) =>
        container.get<FulfilIdentityErasure>("BackOfficeFulfilIdentityErasure").run(id, proof)
      }
    />
  );
}
