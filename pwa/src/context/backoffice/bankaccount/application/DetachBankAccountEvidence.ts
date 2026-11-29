import { inject, injectable } from "inversify";
import type { BankAccountEvidenceRepository } from "../domain/BankAccountEvidence";

/**
 * Removes one evidence link from a bank account. The document is not erased: it stays filed and
 * may be attached again, to this account or another.
 */
@injectable()
export class DetachBankAccountEvidence {
  constructor(
    @inject("BackOfficeBankAccountEvidenceRepository")
    private readonly repository: BankAccountEvidenceRepository,
  ) {}

  run(accountId: string, evidenceId: string): Promise<void> {
    return this.repository.detach(accountId, evidenceId);
  }
}
