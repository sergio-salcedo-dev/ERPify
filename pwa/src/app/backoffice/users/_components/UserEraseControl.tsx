"use client";

import { useTranslations } from "next-intl";
import { SLOT } from "@/components/erpify";
import { container } from "@/context/shared/dependency-injection/infrastructure/Container";
import { FulfilIdentityErasure } from "@/context/backoffice/user/application/FulfilIdentityErasure";
import type { User } from "@/context/backoffice/user/domain/User";
import { IrreversibleUserActControl } from "./IrreversibleUserActControl";

interface UserEraseControlProps {
  user: User;
}

/** GDPR erasure of the whole account. The API refuses it for somebody another organization has too. */
export function UserEraseControl({ user }: Readonly<UserEraseControlProps>) {
  const t = useTranslations("users");

  return (
    <IrreversibleUserActControl
      act="erase"
      words={{
        title: t("erase.title"),
        self: t("erase.self"),
        purpose: t("erase.purpose"),
        action: t("erase.action"),
        actionHint: t("erase.actionHint", { email: user.email }),
        question: t("erase.question"),
        consequence: t("erase.consequence", { email: SLOT }),
        type: t("erase.type", { email: SLOT }),
        cancel: t("erase.cancel"),
        cancelLabel: t("erase.cancelLabel"),
        continue: t("erase.continue"),
        continueLabel: t("erase.continueLabel"),
        continueHint: t("erase.continueHint", { email: user.email }),
        proofTitle: t("erase.proofTitle"),
        proofBody: t("erase.proofBody", { email: user.email }),
        confirm: t("erase.confirm"),
        done: t("erase.done"),
        failed: t("erase.failed"),
        unknown: t("erase.unknown"),
        unknownDetail: t("erase.unknownDetail"),
        back: t("back"),
      }}
      user={user}
      run={(id, proof) =>
        container.get<FulfilIdentityErasure>("BackOfficeFulfilIdentityErasure").run(id, proof)
      }
    />
  );
}
