import { inject, injectable } from "inversify";
import { API_ENDPOINTS } from "@/context/shared/http-client/infrastructure/ApiEndpoints";
import type { HttpClient } from "@/context/shared/http-client/domain/HttpClient";
import {
  passwordProofBody,
  type PasswordProofBody,
} from "@/context/shared/access/infrastructure/passwordProofBody";
import type {
  ResetSecondFactorCommand,
  ResetSecondFactorRepository,
} from "../domain/ResetSecondFactorRepository";

type ResetSecondFactorRequest = PasswordProofBody & { confirmLockedFactor?: true };

/**
 * Live adapter for the administrative reset: POSTs the caller's proof — and `confirmLockedFactor: true` only when the
 * caller confirmed a locked factor, so an unconfirmed request never claims a yes — to the target's reset endpoint.
 * Every credential travels in the body. The 204 carries nothing; the `HttpClient` throws a typed `HttpError` on any
 * other answer (403 `forbidden`, `invalid-current-password` or `invalid-second-factor-code`; 409
 * `self-second-factor-reset-forbidden`, `second-factor-not-enrolled` or `second-factor-locked-confirmation-required`;
 * 404 `user-not-found`; 429 once the shared proof budget is spent), which the control maps to its error surfaces.
 */
@injectable()
export class ApiResetSecondFactorRepository implements ResetSecondFactorRepository {
  constructor(@inject("HttpClient") private readonly httpClient: HttpClient) {}

  async reset(id: string, { proof, confirmLockedFactor }: ResetSecondFactorCommand): Promise<void> {
    const body: ResetSecondFactorRequest = confirmLockedFactor
      ? { ...passwordProofBody(proof), confirmLockedFactor: true }
      : passwordProofBody(proof);
    await this.httpClient.post<ResetSecondFactorRequest, void>(
      API_ENDPOINTS.BACKOFFICE.USERS.RESET_SECOND_FACTOR(id),
      body,
    );
  }
}
