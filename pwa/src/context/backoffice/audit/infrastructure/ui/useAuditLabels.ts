"use client";

import { useMemo } from "react";
import {
  humanizeAuditAction,
  humanizeAuditField,
} from "@/context/backoffice/audit/application/humanizeAuditToken";
import { ActorType } from "@/context/backoffice/audit/domain/AuditEntry";
import { Locale } from "@/context/shared/i18n/domain/Locale";
import { useSurfaceTranslations } from "@/context/shared/i18n/infrastructure/ui/useSurfaceTranslations";

export interface AuditLabel {
  text: string;
  /**
   * The language `text` is in where it is not the surface's: a token with no entry of its own is spelled out
   * from the token, whose words are English.
   */
  lang?: Locale;
}

interface AuditLabels {
  /** The readable line of an `action`; the raw token is always rendered beside it. */
  action: (token: string) => AuditLabel;
  /** The readable name of a diff `field`; the raw key is always rendered beside it. */
  field: (key: string) => AuditLabel;
  /** Who or what acted. An unknown type is shown as it is stored. */
  actorType: (type: string) => AuditLabel;
}

/**
 * The readable names of the tokens an audit entry is made of, in the language of the surface.
 *
 * The catalogue names the actions and fields the API writes today. The `ROUTE_*` family is open-ended and a
 * new token may arrive before its name does, so anything else falls back to the token's own words.
 */
export function useAuditLabels(): AuditLabels {
  const t = useSurfaceTranslations("history");

  return useMemo<AuditLabels>(() => {
    const actions = new Map<string, string>(
      Object.entries({
        BANK_CREATED: t("action.bankCreated"),
        BANK_UPDATED: t("action.bankUpdated"),
        BANK_DELETED: t("action.bankDeleted"),
        BANK_ACCOUNT_CREATED: t("action.bankAccountCreated"),
        BANK_ACCOUNT_UPDATED: t("action.bankAccountUpdated"),
        BANK_ACCOUNT_DELETED: t("action.bankAccountDeleted"),
        BANK_ACCOUNTS_VIEWED: t("action.bankAccountsViewed"),
        ACCESS_DENIED: t("action.accessDenied"),
        GDPR_ERASURE_EXECUTED: t("action.gdprErasureExecuted"),
        BANK_ACCOUNT_EVIDENCE_CREATED: t("action.bankAccountEvidenceCreated"),
        BANK_ACCOUNT_EVIDENCE_UPDATED: t("action.bankAccountEvidenceUpdated"),
        BANK_ACCOUNT_EVIDENCE_DELETED: t("action.bankAccountEvidenceDeleted"),
        BANK_ACCOUNTS_SEARCHED: t("action.bankAccountsSearched"),
        BANK_ACCOUNT_LOOKED_UP_BY_IBAN: t("action.bankAccountLookedUpByIban"),
        BANK_ACCOUNT_IBAN_LOOKUP_MISSED: t("action.bankAccountIbanLookupMissed"),
        DOCUMENT_READ: t("action.documentRead"),
        DOCUMENT_PREVIEW_READ: t("action.documentPreviewRead"),
        AUDIT_TRAIL_READ: t("action.auditTrailRead"),
        AUDIT_TRAIL_EXPORTED: t("action.auditTrailExported"),
        GDPR_SUBJECT_ERASED: t("action.gdprSubjectErased"),
        INVALID_CURRENT_PASSWORD: t("action.invalidCurrentPassword"),
        SELF_TARGETED_ACT_REFUSED: t("action.selfTargetedActRefused"),
        ACCOUNT_ACT_REFUSED: t("action.accountActRefused"),
        STORED_IDENTITY_DRIFT_DETECTED: t("action.storedIdentityDriftDetected"),
        INVITATION_CREATED: t("action.invitationCreated"),
        INVITATION_RESENT: t("action.invitationResent"),
        INVITATION_REVOKED: t("action.invitationRevoked"),
        ORGANIZATION_PROVISIONED: t("action.organizationProvisioned"),
        PASSWORD_RECOVERY_THROTTLED: t("action.passwordRecoveryThrottled"),
        RECOVERY_SECRET_MINTED: t("action.recoverySecretMinted"),
        RECOVERY_SECRET_REDEEMED: t("action.recoverySecretRedeemed"),
        RECOVERY_SECRET_REVOKED: t("action.recoverySecretRevoked"),
        RECOVERY_SECRET_REDEMPTION_COMPENSATED: t("action.recoverySecretRedemptionCompensated"),
        RECOVERY_SECRET_REDEMPTION_INTERRUPTED: t("action.recoverySecretRedemptionInterrupted"),
        SECOND_FACTOR_ENROLMENT_STARTED: t("action.secondFactorEnrolmentStarted"),
        SECOND_FACTOR_ENABLED: t("action.secondFactorEnabled"),
        SECOND_FACTOR_DISABLED: t("action.secondFactorDisabled"),
        SECOND_FACTOR_RESET: t("action.secondFactorReset"),
        SECOND_FACTOR_LOCKED: t("action.secondFactorLocked"),
        SECOND_FACTOR_CODE_REFUSED: t("action.secondFactorCodeRefused"),
        SECOND_FACTOR_CODE_REPLAYED: t("action.secondFactorCodeReplayed"),
        SECOND_FACTOR_RECOVERY_CODES_GENERATED: t("action.secondFactorRecoveryCodesGenerated"),
        SECOND_FACTOR_RECOVERY_CODE_USED: t("action.secondFactorRecoveryCodeUsed"),
        SECOND_FACTOR_LOCK_ADMINISTRATORS_ALERTED: t(
          "action.secondFactorLockAdministratorsAlerted",
        ),
        SECOND_FACTOR_RESET_ADMINISTRATORS_ALERTED: t(
          "action.secondFactorResetAdministratorsAlerted",
        ),
        ACCOUNT_LOCKOUT_NOTIFIED: t("action.accountLockoutNotified"),
        ACCOUNT_LOCKOUT_ADMINISTRATORS_ALERTED: t("action.accountLockoutAdministratorsAlerted"),
        ACCOUNT_SECURED: t("action.accountSecured"),
        ACCOUNT_UNLOCKED_BY_ADMIN: t("action.accountUnlockedByAdmin"),
        USER_JOINED: t("action.userJoined"),
        USER_LOCKED: t("action.userLocked"),
        USER_MEMBERSHIP_GRANTED: t("action.userMembershipGranted"),
        USER_ROLES_CHANGED: t("action.userRolesChanged"),
        USER_ROLES_REQUESTED: t("action.userRolesRequested"),
        USER_ROLES_GRANTED: t("action.userRolesGranted"),
        USER_SUSPENDED: t("action.userSuspended"),
        USER_REINSTATED: t("action.userReinstated"),
        USER_DEACTIVATED: t("action.userDeactivated"),
        USER_AVATAR_SET: t("action.userAvatarSet"),
        USER_AVATAR_REPLACED: t("action.userAvatarReplaced"),
        USER_AVATAR_REMOVED: t("action.userAvatarRemoved"),
        USER_AVATAR_WRITE_REFUSED: t("action.userAvatarWriteRefused"),
      }),
    );
    const fields = new Map<string, string>(
      Object.entries({
        name: t("field.name"),
        shortName: t("field.code"),
        holderName: t("field.holder"),
        iban: t("field.iban"),
        bic: t("field.bic"),
        alias: t("field.alias"),
        currency: t("field.currency"),
        status: t("field.status"),
        bankId: t("field.bank"),
      }),
    );
    const actorTypes = new Map<string, string>([
      [ActorType.User, t("actorType.user")],
      [ActorType.System, t("actorType.system")],
      [ActorType.ApiKey, t("actorType.apiKey")],
      [ActorType.Anonymous, t("actorType.anonymous")],
    ]);
    const labelOf = (known: string | undefined, fallback: string): AuditLabel =>
      known === undefined ? { text: fallback, lang: Locale.EN } : { text: known };

    return {
      action: (token) => labelOf(actions.get(token), humanizeAuditAction(token)),
      field: (key) => labelOf(fields.get(key), humanizeAuditField(key)),
      actorType: (type) => labelOf(actorTypes.get(type), type),
    };
  }, [t]);
}
