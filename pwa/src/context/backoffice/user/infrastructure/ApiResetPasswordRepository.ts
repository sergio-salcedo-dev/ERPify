import { inject, injectable } from "inversify";
import { API_ENDPOINTS } from "@/context/shared/http-client/infrastructure/ApiEndpoints";
import type { ApiRequestBody } from "@/context/shared/http-client/infrastructure/apiContract.generated";
import { HttpError } from "@/context/shared/http-client/domain/HttpError";
import { HttpStatus } from "@/context/shared/http-client/domain/HttpStatus";
import type { HttpClient } from "@/context/shared/http-client/domain/HttpClient";
import { uuidV7 } from "@/context/shared/uuid/infrastructure/uuidV7";
import { markCredentialReplaced } from "@/context/shared/navigation/infrastructure/credentialReplacement";
import {
  leftWithoutAccess,
  type CredentialReplacedBody,
} from "@/context/shared/access/infrastructure/sessionNotOpened";
import type { ResetPasswordCommand } from "../domain/ResetPasswordCommand";
import type { ResetPasswordRepository } from "../domain/ResetPasswordRepository";
import {
  ResetPasswordOutcomeKind,
  ResetPasswordProblemType,
  type ResetPasswordOutcome,
} from "../domain/ResetPasswordOutcome";
import { oneSessionChangeAtATime } from "@/context/shared/access/infrastructure/sessionChange";

/**
 * Maps the reset-password HTTP contract to a {@link ResetPasswordOutcome}:
 *
 *  - 204 → reset (httpOnly session cookie set server-side).
 *  - 200 → reset-without-access (the password changed; the organization suspended the
 *    person, so no session was opened).
 *  - type `invalid-token` → invalid-link (dead token — routed by type, never the
 *    status alone).
 *  - 403 + type `account-suspended` → suspended.
 *  - 403 + type `account-deactivated` → deactivated.
 *  - type `validation-failed` → validation-error (the password failed policy).
 *  - type `second-factor-required` → second-factor-required (ask for a code and
 *    repeat the request).
 *  - 401 `unauthenticated` to a request that carried a code → second-factor-refused:
 *    the API answers a refused code with its uniform 401, which only the sender of a
 *    code can read as one. Any other 401, or one without a code, is not a reset
 *    outcome and is rethrown.
 *  - type `rate-limited` → rate-limited.
 *  - anything else — a generic `forbidden` 403 (an origin/CSRF rejection) or a
 *    transport fault — is rethrown as a generic retryable error; it is not a
 *    reset outcome. The deactivated wall is keyed on the specific
 *    `account-deactivated` type, so a stripped-`Origin` request never mis-renders
 *    the terminal "account not active" wall.
 *
 * The `X-CSRF-Token` header carries a client-generated, single-use CSRF nonce
 * (defense-in-depth): the backend only length-checks it (>= 24), so a v7 UUID
 * (36 chars) satisfies the contract while keeping every client-side id on the one
 * canonical generator (never `crypto.randomUUID`; see `pwa/CLAUDE.md`). It travels
 * as a header, not a body field, because the endpoint rejects any body member its
 * request payload does not declare — and a custom header cannot be forged by a
 * cross-origin form post without clearing a CORS preflight.
 */
@injectable()
export class ApiResetPasswordRepository implements ResetPasswordRepository {
  constructor(@inject("HttpClient") private readonly httpClient: HttpClient) {}

  async reset(command: ResetPasswordCommand): Promise<ResetPasswordOutcome> {
    const code = command.code?.trim();
    const request: ApiRequestBody<"identity_reset_password"> = code
      ? { token: command.token, password: command.password, code }
      : { token: command.token, password: command.password };
    try {
      return await oneSessionChangeAtATime(async () => {
        const body = await this.httpClient.post<typeof request, CredentialReplacedBody>(
          API_ENDPOINTS.BACKOFFICE.RESET_PASSWORD,
          request,
          undefined,
          { headers: { "X-CSRF-Token": uuidV7() } },
        );
        // No marker: it tells the other tabs a new cookie replaced theirs, and here none did.
        if (leftWithoutAccess(body)) {
          return { kind: ResetPasswordOutcomeKind.RESET_WITHOUT_ACCESS };
        }
        markCredentialReplaced();
        return { kind: ResetPasswordOutcomeKind.RESET };
      });
    } catch (error) {
      if (error instanceof HttpError) {
        return this.toOutcome(error, code !== undefined && code !== "");
      }
      throw error;
    }
  }

  private toOutcome(error: HttpError, sentCode: boolean): ResetPasswordOutcome {
    const { problem } = error;
    if (problem.type === ResetPasswordProblemType.INVALID_TOKEN) {
      return { kind: ResetPasswordOutcomeKind.INVALID_LINK };
    }
    if (problem.type === ResetPasswordProblemType.SECOND_FACTOR_REQUIRED) {
      return { kind: ResetPasswordOutcomeKind.SECOND_FACTOR_REQUIRED };
    }
    if (
      sentCode &&
      problem.status === HttpStatus.UNAUTHORIZED &&
      problem.type === ResetPasswordProblemType.UNAUTHENTICATED
    ) {
      return { kind: ResetPasswordOutcomeKind.SECOND_FACTOR_REFUSED };
    }
    if (problem.type === ResetPasswordProblemType.RATE_LIMITED) {
      return { kind: ResetPasswordOutcomeKind.RATE_LIMITED };
    }
    if (problem.status === HttpStatus.FORBIDDEN) {
      if (problem.type === ResetPasswordProblemType.ACCOUNT_SUSPENDED) {
        return { kind: ResetPasswordOutcomeKind.SUSPENDED };
      }
      if (problem.type === ResetPasswordProblemType.ACCOUNT_DEACTIVATED) {
        return { kind: ResetPasswordOutcomeKind.DEACTIVATED };
      }
    }
    if (problem.type === ResetPasswordProblemType.VALIDATION_FAILED) {
      return {
        kind: ResetPasswordOutcomeKind.VALIDATION_ERROR,
        violations: problem.violations ?? [],
      };
    }
    throw error;
  }
}
