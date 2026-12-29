import { inject, injectable } from "inversify";
import { API_ENDPOINTS } from "@/context/shared/http-client/infrastructure/ApiEndpoints";
import { HttpError } from "@/context/shared/http-client/domain/HttpError";
import { HttpStatus } from "@/context/shared/http-client/domain/HttpStatus";
import type { HttpClient } from "@/context/shared/http-client/domain/HttpClient";
import type { LoginCredentials } from "../domain/LoginCredentials";
import type { LoginRepository } from "../domain/LoginRepository";
import { LoginOutcomeKind, LoginProblemType, type LoginOutcome } from "../domain/LoginOutcome";
import { oneSessionChangeAtATime } from "@/context/shared/access/infrastructure/sessionChange";

/**
 * Whether the server — or a gateway in front of it — failed rather than refused: every 5xx, whatever its
 * `type`. A 500 here can follow a credential the server already accepted (an identity with no organization
 * to sign it into), so reading it as a credentials problem would tell a user with the right password that
 * it is wrong.
 */
function isServerFailure(status: number): boolean {
  return status >= HttpStatus.INTERNAL_SERVER_ERROR && status < 600;
}

/**
 * Maps the session sign-in HTTP contract to a {@link LoginOutcome}:
 *
 *  - 204 → authenticated (httpOnly cookie set server-side).
 *  - 401 + type `second-factor-required` → second-factor-required: the password was right and the identity holds
 *    an enabled second factor; the caller repeats the same credentials with a `code`.
 *  - type `rate-limited` to a request that carried a code → rate-limited: the second step's per-identity code
 *    budget, reachable only behind the right password. A 429 to the password alone keeps collapsing into
 *    invalid-credentials, as every other 4xx does, so the first step answers nothing new.
 *  - 403 + type `account-suspended` → suspended.
 *  - 403 + type `account-deactivated` → deactivated.
 *  - 403 + type `forbidden` → rethrow: a generic origin/CSRF rejection is not a
 *    login outcome, so the form surfaces it as a generic retryable error rather
 *    than mislabelling it as bad credentials (or mis-rendering the deactivated
 *    wall — that wall is keyed on the specific `account-deactivated` type).
 *  - any 5xx → request-failed (the server, or a gateway in front of it, failed;
 *    never a credentials problem — a 500 can follow an accepted password).
 *  - 401 / any other 4xx → invalid-credentials (kept indistinguishable for
 *    neutrality — wrong password, unknown email, invited, and a suspended,
 *    deactivated or locked identity all collapse).
 *
 * Routing is on `problem.type`, never the status alone: several 403s carry
 * different meaning. A generic `forbidden` 403 and a non-HTTP failure
 * (network/transport) are not login outcomes, so they propagate.
 */
@injectable()
export class ApiLoginRepository implements LoginRepository {
  constructor(@inject("HttpClient") private readonly httpClient: HttpClient) {}

  async login(credentials: LoginCredentials): Promise<LoginOutcome> {
    try {
      await oneSessionChangeAtATime(() =>
        this.httpClient.post<LoginCredentials, void>(
          API_ENDPOINTS.BACKOFFICE.LOGIN,
          this.body(credentials),
        ),
      );
      return { kind: LoginOutcomeKind.AUTHENTICATED };
    } catch (error) {
      if (error instanceof HttpError) {
        return this.toOutcome(error, Boolean(credentials.code?.trim()));
      }
      throw error;
    }
  }

  /** A blank code is left out: the API evaluates a code that is present, so an empty one would be a refusal. */
  private body({ email, password, code }: LoginCredentials): LoginCredentials {
    const trimmed = code?.trim();
    return trimmed ? { email, password, code: trimmed } : { email, password };
  }

  private toOutcome(error: HttpError, sentCode: boolean): LoginOutcome {
    const { problem } = error;
    if (sentCode && problem.type === LoginProblemType.RATE_LIMITED) {
      return { kind: LoginOutcomeKind.RATE_LIMITED };
    }
    if (
      problem.status === HttpStatus.UNAUTHORIZED &&
      problem.type === LoginProblemType.SECOND_FACTOR_REQUIRED
    ) {
      return { kind: LoginOutcomeKind.SECOND_FACTOR_REQUIRED };
    }
    if (problem.status === HttpStatus.FORBIDDEN) {
      if (problem.type === LoginProblemType.ACCOUNT_SUSPENDED) {
        return { kind: LoginOutcomeKind.SUSPENDED };
      }
      if (problem.type === LoginProblemType.ACCOUNT_DEACTIVATED) {
        return { kind: LoginOutcomeKind.DEACTIVATED };
      }
      if (problem.type === LoginProblemType.FORBIDDEN) {
        throw error;
      }
    }
    if (isServerFailure(problem.status)) {
      return { kind: LoginOutcomeKind.REQUEST_FAILED };
    }
    return { kind: LoginOutcomeKind.INVALID_CREDENTIALS };
  }
}
