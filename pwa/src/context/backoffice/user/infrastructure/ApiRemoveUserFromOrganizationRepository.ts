import { inject, injectable } from "inversify";
import type { PasswordProof } from "@/context/shared/access/domain/PasswordProof";
import { passwordProofBody } from "@/context/shared/access/infrastructure/passwordProofBody";
import { API_ENDPOINTS } from "@/context/shared/http-client/infrastructure/ApiEndpoints";
import type { ApiRequestBody } from "@/context/shared/http-client/infrastructure/apiContract.generated";
import type { HttpClient } from "@/context/shared/http-client/domain/HttpClient";
import type { RemoveUserFromOrganizationRepository } from "../domain/RemoveUserFromOrganizationRepository";

/** POSTs the caller's proof to the person's `remove` action. A refusal is the client's typed `HttpError`. */
@injectable()
export class ApiRemoveUserFromOrganizationRepository implements RemoveUserFromOrganizationRepository {
  constructor(@inject("HttpClient") private readonly httpClient: HttpClient) {}

  async remove(id: string, proof: PasswordProof): Promise<void> {
    const body: ApiRequestBody<"backoffice_user_remove"> = passwordProofBody(proof);
    await this.httpClient.post(API_ENDPOINTS.BACKOFFICE.USERS.REMOVE(id), body);
  }
}
