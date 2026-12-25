/** Wildcard: a session holding it satisfies every permission check. */
export const PERMISSION_WILDCARD = "*" as const;

/**
 * The permissions this console gates on, byte-identical to the strings the API declares in its authorization
 * policy and enforces with `#[IsGranted]`. Nothing derives one side from the other, so a mismatch is silent —
 * a gate that never opens, with no error anywhere. Copy the string; never re-spell it.
 *
 * A deliberate subset of the API's vocabulary: it is the set of permissions the PWA gates on, and `/me` entries the
 * client does not declare are discarded on the way in. Declare a permission here only when something gates on it.
 *
 * Identity administration is not CRUD: the capabilities are invite, change-status, change-roles, revoke or
 * resend a pending invitation, reset another identity's second factor, and the separate GDPR erase — each its own
 * permission, none of them a generic write or delete. Granting the ADMIN role is a capability of its own on top
 * of invite/change-roles, so the act of minting another administrator is named rather than implied by whoever may
 * invite.
 */
export const Permission = {
  AUDIT_TRAIL_READ: "auditTrail.read",
  BANK_WRITE: "bank.write",
  BANK_ACCOUNT_READ_EVIDENCE: "bankAccount.readEvidence",
  BANK_ACCOUNT_ATTACH_EVIDENCE: "bankAccount.attachEvidence",
  DOCUMENT_WRITE: "document.write",
  DOCUMENT_DOWNLOAD: "document.download",
  DOCUMENT_ERASE: "document.erase",
  ORGANIZATION_READ: "organization.read",
  USERS_READ: "users.read",
  USERS_INVITE: "users.invite",
  USERS_CHANGE_STATUS: "users.changeStatus",
  USERS_CHANGE_ROLES: "users.changeRoles",
  USERS_GRANT_ADMIN: "users.grantAdmin",
  USERS_REVOKE_INVITATION: "users.revokeInvitation",
  USERS_RESEND_INVITATION: "users.resendInvitation",
  USERS_ERASE: "users.erase",
  USERS_RESET_SECOND_FACTOR: "users.resetSecondFactor",
} as const;
export type Permission = (typeof Permission)[keyof typeof Permission];
/** A held permission may be a concrete permission or the wildcard. */
export type HeldPermission = Permission | typeof PERMISSION_WILDCARD;
export const ALL_PERMISSIONS: readonly Permission[] = Object.values(Permission);
