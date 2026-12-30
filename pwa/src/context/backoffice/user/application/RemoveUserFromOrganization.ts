import { inject, injectable } from "inversify";
import type { PasswordProof } from "@/context/shared/access/domain/PasswordProof";
import type { RemoveUserFromOrganizationRepository } from "../domain/RemoveUserFromOrganizationRepository";

/**
 * Takes a person out of the organization the operator works in. Resolves to `void`: they are no longer in its
 * register, so the caller leaves the detail.
 */
@injectable()
export class RemoveUserFromOrganization {
  constructor(
    @inject("BackOfficeRemoveUserFromOrganizationRepository")
    private readonly repository: RemoveUserFromOrganizationRepository,
  ) {}

  async run(id: string, proof: PasswordProof): Promise<void> {
    return this.repository.remove(id, proof);
  }
}
