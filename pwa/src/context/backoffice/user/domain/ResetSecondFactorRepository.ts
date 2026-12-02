import type { PasswordProof } from "@/context/shared/access/domain/PasswordProof";

/** What an administrator presents to reset another identity's second factor. */
export interface ResetSecondFactorCommand {
  /** The CALLER's proof — their own password and, when they hold a factor, their own code. Never the target's. */
  proof: PasswordProof;
  /**
   * The caller's explicit yes to resetting a factor whose second step is hard-locked: somebody entered ten wrong
   * codes behind the right password, so the reset leaves the account to that password. Without it a locked factor
   * answers 409 `second-factor-locked-confirmation-required` and nothing changes; it is ignored otherwise.
   */
  confirmLockedFactor: boolean;
}

/**
 * Identity-shaped write port for the administrative second-factor reset, the sibling of the other authority writes:
 * it removes the target's factor and recovery codes, ends every session of the target and mails its owner, so the
 * target signs in with the password alone and may enrol again. Resolves on the 204; every refusal is the transport's
 * `HttpError`, read by its problem `type`.
 */
export interface ResetSecondFactorRepository {
  reset(id: string, command: ResetSecondFactorCommand): Promise<void>;
}
