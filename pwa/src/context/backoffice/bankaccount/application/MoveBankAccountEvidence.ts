import { inject, injectable } from "inversify";
import type { BankAccountEvidenceRepository } from "../domain/BankAccountEvidence";

/**
 * Moves one evidence link onto another bank account — the correction for a misfiled document. The
 * document itself does not change and is not erased; moving onto the same account changes nothing.
 */
@injectable()
export class MoveBankAccountEvidence {
  constructor(
    @inject("BackOfficeBankAccountEvidenceRepository")
    private readonly repository: BankAccountEvidenceRepository,
  ) {}

  run(accountId: string, evidenceId: string, targetAccountId: string): Promise<void> {
    return this.repository.move(accountId, evidenceId, targetAccountId);
  }
}
