/**
 * Access-level user status — an authentication/authorization primitive, NOT a
 * business attribute. Gates the auth layer: only ACTIVE authenticates; INVITED
 * (never signed in), REVOKED (invitation withdrawn before it was accepted) and
 * SUSPENDED (barred by the organization until it lifts it) are all hard stops.
 * SUSPENDED is of one organization: the person's account stays in service, and
 * no organization has an act that retires it. Business statuses
 * (CustomerStatus/EmployeeStatus) are separate even when names overlap; never
 * reuse this enum for them. See the IAM design spec.
 */
export const UserStatus = {
  INVITED: "INVITED",
  ACTIVE: "ACTIVE",
  SUSPENDED: "SUSPENDED",
  REVOKED: "REVOKED",
} as const;
export type UserStatus = (typeof UserStatus)[keyof typeof UserStatus];
