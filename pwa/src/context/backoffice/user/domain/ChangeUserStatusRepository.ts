import type { PasswordProof } from "@/context/shared/access/domain/PasswordProof";
import type { UserStatus } from "@/context/shared/access/domain/UserStatus";
import type { User } from "./User";

/**
 * The statuses an administrator may move a member to. ACTIVE lifts a suspension and nothing else; the other
 * statuses are reached by the invitation lifecycle. Neither touches the person's account.
 */
export type UserStatusTransition = typeof UserStatus.ACTIVE | typeof UserStatus.SUSPENDED;

/**
 * Identity-shaped write port for the lifecycle transition, the sibling of {@link InviteUserRepository}: the
 * console suspends and reinstates through a dedicated use case, never the generic `CrudRepository.update()` (which
 * stays a typed no-op — identity administration is not CRUD). `changeStatus` resolves to the transitioned
 * {@link User} so the detail surface can reflect the new status in place. The transition is proved with the
 * CALLER's current password, so a borrowed session cannot suspend or reinstate another person on its own; a wrong
 * password rejects with `invalid-current-password`, and a caller holding an enabled second factor also presents its
 * code (a missing or refused one rejects with `invalid-second-factor-code`).
 */
export interface ChangeUserStatusRepository {
  changeStatus(id: string, status: UserStatusTransition, proof: PasswordProof): Promise<User>;
}
