import type { Role } from "../domain/Role";
import type { UserStatus } from "../domain/UserStatus";

/**
 * The contract types an identity's `status` and `roles` as strings; these read them as the enums the domain
 * declares. The reading is a claim, not a check: a token this build does not know still arrives, and the badges
 * render it as text. The parameter types are what hold the contract — a member it makes nullable is refused here.
 */
export function toUserStatus(token: string): UserStatus {
  return token as UserStatus;
}

export function toRoles(tokens: readonly string[]): Role[] {
  return tokens as Role[];
}
