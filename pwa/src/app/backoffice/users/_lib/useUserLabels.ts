"use client";

import { useTranslations } from "next-intl";
import { Role } from "@/context/shared/access/domain/Role";
import { UserStatus } from "@/context/shared/access/domain/UserStatus";
import { Locale } from "@/context/shared/i18n/domain/Locale";
import type { UserColumnKey } from "./userColumns";

export interface UserLabel {
  text: string;
  /** The language `text` is in where it is not the reader's: a raw token is an English word. */
  lang?: Locale;
}

const labelOf = (known: string | undefined, token: string): UserLabel =>
  known === undefined ? { text: token, lang: Locale.EN } : { text: known };

/**
 * Display labels for the access enums shown across the user UI (form, filters, badges), in the reader's
 * language. The exhaustive `Record`s fail the build until a new `Role` or `UserStatus` has its label.
 *
 * Both values arrive from the API as strings the type only promises: one this build does not know is shown as
 * its raw token, declared English, rather than as nothing.
 */
export function useUserLabels(): Readonly<{
  role: (role: string) => UserLabel;
  status: (status: string) => UserLabel;
}> {
  const t = useTranslations("users");
  const roles: Record<Role, string> = {
    [Role.VIEWER]: t("role.viewer"),
    [Role.EDITOR]: t("role.editor"),
    [Role.MANAGER]: t("role.manager"),
    [Role.ADMIN]: t("role.admin"),
    [Role.AUDIT_READER]: t("role.auditReader"),
  };
  const statuses: Record<UserStatus, string> = {
    [UserStatus.INVITED]: t("status.invited"),
    [UserStatus.ACTIVE]: t("status.active"),
    [UserStatus.SUSPENDED]: t("status.suspended"),
    [UserStatus.DEACTIVATED]: t("status.deactivated"),
    [UserStatus.REVOKED]: t("status.revoked"),
  };
  return {
    role: (role) => labelOf((roles as Record<string, string | undefined>)[role], role),
    status: (status) => labelOf((statuses as Record<string, string | undefined>)[status], status),
  };
}

/** The columns of the users list, named alike in its headers, its column picker and its sort menu. */
export function useUserColumnLabels(): Readonly<Record<UserColumnKey, string>> {
  const t = useTranslations("users");
  return {
    email: t("field.email"),
    roles: t("field.roles"),
    status: t("field.status"),
    createdAt: t("field.created"),
    updatedAt: t("field.updated"),
  };
}
