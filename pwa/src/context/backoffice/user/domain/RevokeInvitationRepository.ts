/**
 * Identity-shaped write port for withdrawing a pending invitation, the counterpart of
 * {@link InviteUserRepository}: an invitation that should never have been sent is withdrawn through its own use
 * case, never the generic `CrudRepository.delete()` — identity administration is not CRUD, and nobody is
 * deleted here: the token stops being redeemable, and there was no account behind the row that leaves the register.
 *
 * Keyed by the id of that row, not by an invitation id, which is knowledge the console does not hold. Resolves to `void` — the API answers 204 with no body, and
 * a user with nothing revocable is a 404, not an empty success.
 */
export interface RevokeInvitationRepository {
  revoke(userId: string): Promise<void>;
}
