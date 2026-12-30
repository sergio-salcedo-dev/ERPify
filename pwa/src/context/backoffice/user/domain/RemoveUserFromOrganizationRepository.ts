import type { PasswordProof } from "@/context/shared/access/domain/PasswordProof";

/**
 * Write port for taking a person out of the organization the operator works in. It resolves to `void` in both of its
 * outcomes, whether or not the account went too, because telling them apart would say who works elsewhere.
 *
 * The CALLER's `currentPassword` travels with the request, and their code when they hold an enabled second factor: the
 * act is irreversible, so a borrowed session must not be enough.
 */
export interface RemoveUserFromOrganizationRepository {
  remove(id: string, proof: PasswordProof): Promise<void>;
}
