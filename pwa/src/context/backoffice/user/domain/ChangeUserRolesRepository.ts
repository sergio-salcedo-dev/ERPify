import type { PasswordProof } from "@/context/shared/access/domain/PasswordProof";
import type { Role } from "@/context/shared/access/domain/Role";
import type { User } from "./User";

/**
 * Identity-shaped write port for the authorization map, the sibling of `ChangeUserStatusRepository`: the
 * console re-grants roles through a dedicated use case, never the generic `CrudRepository.update()` (which stays
 * a typed no-op — identity administration is not CRUD). `roles` is the COMPLETE target set, not a delta, so the
 * same set is a legitimate no-op. Resolves to the re-granted {@link User} so the detail reflects it in place.
 *
 * Re-granting authority is proved with the CALLER's current password, so a borrowed session cannot demote or
 * promote another identity on its own; a wrong password rejects with `invalid-current-password`, and a caller holding an enabled second factor also presents its
 * code (a missing or refused one rejects with `invalid-second-factor-code`).
 */
export interface ChangeUserRolesRepository {
  changeRoles(id: string, roles: Role[], proof: PasswordProof): Promise<User>;
}
