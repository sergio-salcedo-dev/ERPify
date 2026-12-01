import { inject, injectable } from "inversify";
import { API_ENDPOINTS } from "@/context/shared/http-client/infrastructure/ApiEndpoints";
import type { HttpClient, ResponseGuard } from "@/context/shared/http-client/domain/HttpClient";
import { markCredentialReplaced } from "@/context/shared/navigation/infrastructure/credentialReplacement";
import {
  passwordProofBody,
  type PasswordProof,
  type PasswordProofBody,
} from "../domain/PasswordProof";
import type { EnabledSecondFactor, TotpEnrolment } from "../domain/SecondFactor";
import type { SecondFactorRepository } from "../domain/SecondFactorRepository";

interface Envelope<T> {
  data: T;
}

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
const isEnrolmentEnvelope: ResponseGuard<Envelope<TotpEnrolment>> = (
  body,
): body is Envelope<TotpEnrolment> => {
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
const isEnabledEnvelope: ResponseGuard<Envelope<EnabledSecondFactor>> = (
  body,
): body is Envelope<EnabledSecondFactor> => {
  const data = envelopeData(body);
  return data !== null && typeof data.enabledAt === "string" && isStringList(data.recoveryCodes);
};

const isRecoveryCodesEnvelope: ResponseGuard<Envelope<{ recoveryCodes: string[] }>> = (
  body,
): body is Envelope<{ recoveryCodes: string[] }> => {
  const data = envelopeData(body);
  return data !== null && isStringList(data.recoveryCodes);
};

/**
 * HTTP adapter over the signed-in identity's own second factor (`docs/api-error-contract.md`, "Two-step verification
 * enrolment" and "Recovery codes and disabling the factor"):
 *
 *  - `POST /me/second-factor/totp` — the password (and the code of a factor already enabled) → 201 `{ secret,
 *    provisioningUri }`.
 *  - `POST /me/second-factor/totp/confirm` — `{ code }` → 200 `{ enabledAt, recoveryCodes }`. The API ends every
 *    session of the identity and signs this device back in, which replaces its cookie: the replacement is marked so
 *    a request still in flight with the old one reloads rather than reading as an expired session.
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
    const { data } = await this.httpClient.post<PasswordProofBody, Envelope<TotpEnrolment>>(
      API_ENDPOINTS.IDENTITY.SECOND_FACTOR_ENROL,
      passwordProofBody(proof),
      isEnrolmentEnvelope,
    );
    return data;
  }

  async confirm(code: string): Promise<EnabledSecondFactor> {
    const { data } = await this.httpClient.post<{ code: string }, Envelope<EnabledSecondFactor>>(
      API_ENDPOINTS.IDENTITY.SECOND_FACTOR_CONFIRM,
      { code: code.trim() },
      isEnabledEnvelope,
    );
    markCredentialReplaced();
    return data;
  }

  async regenerateRecoveryCodes(proof: PasswordProof): Promise<readonly string[]> {
    const { data } = await this.httpClient.post<
      PasswordProofBody,
      Envelope<{ recoveryCodes: string[] }>
    >(
      API_ENDPOINTS.IDENTITY.SECOND_FACTOR_RECOVERY_CODES,
      passwordProofBody(proof),
      isRecoveryCodesEnvelope,
    );
    return data.recoveryCodes;
  }

  async disable(proof: PasswordProof): Promise<void> {
    await this.httpClient.post<PasswordProofBody, void>(
      API_ENDPOINTS.IDENTITY.SECOND_FACTOR_DISABLE,
      passwordProofBody(proof),
    );
  }
}
