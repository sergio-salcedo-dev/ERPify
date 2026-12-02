import { inject, injectable } from "inversify";
import type {
  ResetSecondFactorCommand,
  ResetSecondFactorRepository,
} from "../domain/ResetSecondFactorRepository";

/**
 * Resets another identity's second factor through the dedicated port — an authority write, proved by the caller,
 * never a self-service act (an administrator turns their own factor off from their profile). Resolves to `void`:
 * the detail is re-read afterwards, because the reset changes what it states.
 */
@injectable()
export class ResetUserSecondFactor {
  constructor(
    @inject("BackOfficeResetSecondFactorRepository")
    private readonly repository: ResetSecondFactorRepository,
  ) {}

  async run(id: string, command: ResetSecondFactorCommand): Promise<void> {
    return this.repository.reset(id, command);
  }
}
