import { inject, injectable } from "inversify";
import { API_ENDPOINTS } from "@/context/shared/http-client/infrastructure/ApiEndpoints";
import type {
  ApiRequestBody,
  ApiResponseBody,
} from "@/context/shared/http-client/infrastructure/apiContract.generated";
import {
  MALFORMED_RESPONSE_ENVELOPE,
  type HttpClient,
  type ResponseGuard,
} from "@/context/shared/http-client/domain/HttpClient";
import { leftWithoutAccess } from "./sessionNotOpened";
import { markCredentialReplaced } from "@/context/shared/navigation/infrastructure/credentialReplacement";
import type { PasswordProof } from "../domain/PasswordProof";
import { passwordProofBody } from "@/context/shared/access/infrastructure/passwordProofBody";
import {
  SecondFactorActivationUnreadable,
  type EnabledSecondFactor,
  type TotpEnrolment,
} from "../domain/SecondFactor";
import { HttpError } from "@/context/shared/http-client/domain/HttpError";
import type { SecondFactorRepository } from "../domain/SecondFactorRepository";
import { recoveryCodesIssued } from "../application/unreadRecoveryCodes";
import { oneSessionChangeAtATime } from "./sessionChange";

/** A 2xx whose body the transport could not parse: the act committed, only its answer is unreadable. */
function isUnreadableSuccess(error: unknown): boolean {
  return (
    error instanceof HttpError &&
    error.problem.type === MALFORMED_RESPONSE_ENVELOPE &&
    error.problem.status >= 200 &&
    error.problem.status < 300
  );
}

type EnrolmentResponse = ApiResponseBody<"iam_me_enrol_totp", 201>;
type ConfirmationResponse = ApiResponseBody<"iam_me_confirm_totp", 200>;
type RecoveryCodesResponse = ApiResponseBody<"iam_me_generate_recovery_codes", 201>;

function envelopeData(body: unknown): Record<string, unknown> | null {
  if (typeof body !== "object" || body === null) return null;
  const { data } = body as { data?: unknown };
  if (typeof data !== "object" || data === null) return null;
  return data as Record<string, unknown>;
}

function isStringList(value: unknown): value is string[] {
  return (
    Array.isArray(value) && value.length > 0 && value.every((item) => typeof item === "string")
  );
}

/**
 * The secret is only useful as a pair: the base32 a person types and the URI an app imports. A body missing either,
 * or carrying a URI that is not an `otpauth://` one, fails the guard and becomes a `malformed-response-envelope`
 * rather than an enrolment the user cannot complete.
 */
const isEnrolmentEnvelope: ResponseGuard<EnrolmentResponse> = (body): body is EnrolmentResponse => {
  const data = envelopeData(body);
  return (
    data !== null &&
    typeof data.secret === "string" &&
    data.secret.length > 0 &&
    typeof data.provisioningUri === "string" &&
    data.provisioningUri.startsWith("otpauth://")
  );
};

/** A confirmation without codes would leave the user enabled with no way back but an administrator. */
const isEnabledEnvelope: ResponseGuard<ConfirmationResponse> = (
  body,
): body is ConfirmationResponse => {
  const data = envelopeData(body);
  return data !== null && typeof data.enabledAt === "string" && isStringList(data.recoveryCodes);
};

const isRecoveryCodesEnvelope: ResponseGuard<RecoveryCodesResponse> = (
  body,
): body is RecoveryCodesResponse => {
  const data = envelopeData(body);
  return data !== null && isStringList(data.recoveryCodes);
};

/**
 * HTTP adapter over the signed-in identity's own second factor (`docs/api-error-contract.md`, "Two-step verification
 * enrolment" and "Recovery codes and disabling the factor"):
 *
 *  - `POST /me/second-factor/totp` — the password (and the code of a factor already enabled) → 201 `{ secret,
 *    provisioningUri }`.
 *  - `POST /me/second-factor/totp/confirm` — `{ code }` → 200 `{ enabledAt, recoveryCodes, reason }`. The API ends every
 *    session of the identity and signs this device back in, which replaces its cookie: the replacement is marked so
 *    a request still in flight with the old one reloads rather than reading as an expired session. A 2xx whose body
 *    cannot be read is {@link SecondFactorActivationUnreadable}: on, with its codes lost.
 *  - `POST /me/second-factor/recovery-codes` — the password and a code → 201 `{ recoveryCodes }`.
 *  - `POST /me/second-factor/totp/disable` — the password and a code → 204.
 *
 * No status code is interpreted here: every refusal reaches the caller as the transport's `HttpError`, which routes on
 * its problem `type`. Every credential travels in a body, never a URL or a header.
 */
@injectable()
export class ApiSecondFactorRepository implements SecondFactorRepository {
  constructor(@inject("HttpClient") private readonly httpClient: HttpClient) {}

  async enrol(proof: PasswordProof): Promise<TotpEnrolment> {
    const body: ApiRequestBody<"iam_me_enrol_totp"> = passwordProofBody(proof);
    const { data } = await this.httpClient.post(
      API_ENDPOINTS.IDENTITY.SECOND_FACTOR_ENROL,
      body,
      isEnrolmentEnvelope,
    );
    return data;
  }

  async confirm(code: string): Promise<EnabledSecondFactor> {
    return oneSessionChangeAtATime(() => this.confirmInItsTurn(code));
  }

  private async confirmInItsTurn(code: string): Promise<EnabledSecondFactor> {
    const body: ApiRequestBody<"iam_me_confirm_totp"> = { code: code.trim() };
    try {
      const { data } = await this.httpClient.post(
        API_ENDPOINTS.IDENTITY.SECOND_FACTOR_CONFIRM,
        body,
        isEnabledEnvelope,
      );
      // Said before the turn ends: a sign-out may be next in it.
      recoveryCodesIssued();
      const accessSuspended = leftWithoutAccess({ data });
      // Without access no cookie took the place of the old one, so there is no other session to reload into.
      if (!accessSuspended) markCredentialReplaced();
      return { enabledAt: data.enabledAt, recoveryCodes: data.recoveryCodes, accessSuspended };
    } catch (error) {
      // A 2xx the guard refused still enabled the factor and replaced the cookie; only its codes are lost.
      if (isUnreadableSuccess(error)) {
        markCredentialReplaced();
        throw new SecondFactorActivationUnreadable({ cause: error });
      }
      throw error;
    }
  }

  async regenerateRecoveryCodes(proof: PasswordProof): Promise<readonly string[]> {
    const body: ApiRequestBody<"iam_me_generate_recovery_codes"> = passwordProofBody(proof);
    const { data } = await this.httpClient.post(
      API_ENDPOINTS.IDENTITY.SECOND_FACTOR_RECOVERY_CODES,
      body,
      isRecoveryCodesEnvelope,
    );
    return data.recoveryCodes;
  }

  async disable(proof: PasswordProof): Promise<void> {
    const body: ApiRequestBody<"iam_me_disable_totp"> = passwordProofBody(proof);
    await this.httpClient.post(API_ENDPOINTS.IDENTITY.SECOND_FACTOR_DISABLE, body);
  }
}
