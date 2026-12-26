import { inject, injectable } from "inversify";
import { API_ENDPOINTS } from "@/context/shared/http-client/infrastructure/ApiEndpoints";
import type { ApiRequestBody } from "@/context/shared/http-client/infrastructure/apiContract.generated";
import type { HttpClient } from "@/context/shared/http-client/domain/HttpClient";
import type { Role } from "@/context/shared/access/domain/Role";
import type { User } from "../domain/User";
import type { PasswordProof } from "@/context/shared/access/domain/PasswordProof";
import { passwordProofBody } from "@/context/shared/access/infrastructure/passwordProofBody";
import type { ChangeUserRolesRepository } from "../domain/ChangeUserRolesRepository";
import { isUserSingleResponse, toUser } from "./ApiUserRepository";

/**
 * Live adapter for the role re-grant: PATCHes the complete `{roles}` set, with the caller's `currentPassword`
 * as proof, to the identity's roles endpoint and revalidates the detail resource through the shared
 * {@link isUserSingleResponse} guard. The password travels in the body only — never the URL, never a header.
 * The `HttpClient` throws a typed `HttpError` on any non-2xx (403 for a non-admin or `invalid-current-password`,
 * 409 when the demotion would leave no active administrator, 422 for an empty set or a role outside the
 * vocabulary, 429 once the shared proof budget is spent), which the control maps to its error surfaces.
 */
@injectable()
export class ApiChangeUserRolesRepository implements ChangeUserRolesRepository {
  constructor(@inject("HttpClient") private readonly httpClient: HttpClient) {}

  async changeRoles(id: string, roles: Role[], proof: PasswordProof): Promise<User> {
    const body: ApiRequestBody<"backoffice_user_change_roles"> = {
      roles,
      ...passwordProofBody(proof),
    };
    const response = await this.httpClient.patch(
      API_ENDPOINTS.BACKOFFICE.USERS.CHANGE_ROLES(id),
      body,
      isUserSingleResponse,
    );
    return toUser(response.data);
  }
}
