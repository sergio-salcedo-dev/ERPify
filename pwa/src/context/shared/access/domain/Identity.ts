import type { UserStatus } from "./UserStatus";
import type { HeldPermission } from "./Permission";

/**
 * The identity carried in a session. A projection of the User aggregate limited
 * to what the access layer needs — never the password, never audit fields a
 * client may not see.
 *
 * `roles` holds the backend role names verbatim (e.g. `"ADMIN"`,
 * `"AUDIT_READER"`, `"VIEWER"`). It is a `string[]`, not `Role[]`: the backend
 * vocabulary is a superset of the frontend {@link Role} enum, and forcing an
 * invalid cast would lie about roles the enum does not yet model. Consumers that
 * query a specific role still pass a typed {@link Role}; `string[].includes()`
 * accepts it.
 */
export interface Identity {
  id: string;
  email: string;
  status: UserStatus;
  roles: string[];
  permissions: HeldPermission[];
  /**
   * Whether the identity holds an avatar as of the last `/me`, never which image it is. Absent means the
   * server did not say, which a surface must not read as "none held".
   */
  hasAvatar?: boolean;
  /**
   * A client-side token that moves when this session writes its own avatar; `/me` never carries it. The
   * avatar is served at one stable path, so the token is what makes a replaced one a URL not yet loaded. A
   * re-probe that finds the same user keeps it.
   */
  avatarRevision?: number;
  /**
   * Whether the identity holds an ENABLED second factor as of the last `/me` — what tells a re-proving form to ask
   * for a code beside the password. Absent means the server did not say; a form then asks only once the server
   * answers `invalid-second-factor-code`.
   */
  secondFactorEnabled?: boolean;
}
