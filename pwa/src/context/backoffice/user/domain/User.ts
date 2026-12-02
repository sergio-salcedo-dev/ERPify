import type { UserStatus } from "@/context/shared/access/domain/UserStatus";
import type { Role } from "@/context/shared/access/domain/Role";

export interface UserPrimitives {
  id: string;
  email: string;
  status: UserStatus;
  roles: Role[];
  createdAt: string;
  updatedAt: string;
  /** Whether the user holds an avatar; an absent field reads as `false`. Never an image id. */
  hasAvatar?: boolean;
  /**
   * Whether the user holds an ENABLED second factor. Carried by the detail view only (the register does not state
   * it); an absent field reads as `false`, which offers no reset.
   */
  secondFactorEnabled?: boolean;
  /** Whether that factor's second step is hard-locked after repeated wrong codes; absent reads as `false`. */
  secondFactorLocked?: boolean;
}

/**
 * Identity aggregate (auth/authorization only — never a business entity). The
 * read-side wire contract is `{id, email, status, roles, createdAt, updatedAt, hasAvatar}`, plus
 * `{secondFactorEnabled, secondFactorLocked}` on the detail view:
 * the roles ARE the authorization map, so there is no `permissions` member — the
 * API never returns one (there is no `User.permissions`).
 */
export class User {
  constructor(
    public readonly id: string,
    public readonly email: string,
    public readonly status: UserStatus,
    public readonly roles: Role[],
    public readonly createdAt: string,
    public readonly updatedAt: string,
    public readonly hasAvatar: boolean = false,
    public readonly secondFactorEnabled: boolean = false,
    public readonly secondFactorLocked: boolean = false,
  ) {}

  static fromPrimitives(d: UserPrimitives): User {
    return new User(
      d.id,
      d.email,
      d.status,
      d.roles,
      d.createdAt,
      d.updatedAt,
      d.hasAvatar ?? false,
      d.secondFactorEnabled ?? false,
      d.secondFactorLocked ?? false,
    );
  }
}
