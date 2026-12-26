import { inject, injectable } from "inversify";
import { API_ENDPOINTS } from "@/context/shared/http-client/infrastructure/ApiEndpoints";
import type { ApiRequestBody } from "@/context/shared/http-client/infrastructure/apiContract.generated";
import type { HttpClient } from "@/context/shared/http-client/domain/HttpClient";
import type { InviteUserInput, InviteUserRepository } from "../domain/InviteUserRepository";

/**
 * Live adapter for the invitation alta: POSTs `{email, roles}` — plus the caller's `currentPassword` (and the
 * caller's own second-factor `code`) when the input carries one, which is the case exactly when ADMIN is granted —
 * to the invitation create endpoint. The password and the code travel in the body only. The 201 carries no body, so
 * there is nothing to validate — the `HttpClient` throws a typed `HttpError` on any non-2xx (403 when not an ADMIN,
 * `invalid-current-password` or `invalid-second-factor-code`, 422 with per-field violations on a bad payload, 429
 * once the shared proof budget is spent), which the form maps to its surface.
 */
@injectable()
export class ApiInviteUserRepository implements InviteUserRepository {
  constructor(@inject("HttpClient") private readonly httpClient: HttpClient) {}

  async invite(input: InviteUserInput): Promise<void> {
    const body: ApiRequestBody<"backoffice_invitation_create"> = {
      email: input.email,
      roles: input.roles,
      currentPassword: input.currentPassword,
      code: input.code,
    };
    await this.httpClient.post(API_ENDPOINTS.BACKOFFICE.INVITATIONS.CREATE, body);
  }
}
