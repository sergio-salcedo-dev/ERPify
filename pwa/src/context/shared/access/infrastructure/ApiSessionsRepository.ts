import { inject, injectable } from "inversify";
import { API_ENDPOINTS } from "@/context/shared/http-client/infrastructure/ApiEndpoints";
import type {
  ApiRequestBody,
  ApiResponseBody,
} from "@/context/shared/http-client/infrastructure/apiContract.generated";
import type { HttpClient, ResponseGuard } from "@/context/shared/http-client/domain/HttpClient";
import {
  announceCredentialReplacement,
  ReplacementOutcome,
} from "@/context/shared/navigation/infrastructure/credentialReplacement";
import { HttpError } from "@/context/shared/http-client/domain/HttpError";
import { mayHaveSwitched } from "../domain/organizationSwitchOutcome";
import type { Membership } from "../domain/Identity";
import type { SessionSummary } from "../domain/SessionSummary";
import type { SessionsRepository } from "../domain/SessionsRepository";

type SessionsEnvelope = ApiResponseBody<"iam_my_sessions", 200>;
type SessionRow = SessionsEnvelope["data"][number];

function isSessionRow(value: unknown): value is SessionRow {
  if (typeof value !== "object" || value === null) return false;
  const candidate = value as Partial<SessionRow>;
  return (
    typeof candidate.id === "string" &&
    typeof candidate.device === "string" &&
    typeof candidate.createdAt === "string" &&
    typeof candidate.current === "boolean"
  );
}

const isSessionsEnvelope: ResponseGuard<SessionsEnvelope> = (body): body is SessionsEnvelope => {
  if (typeof body !== "object" || body === null) return false;
  const candidate = body as Partial<SessionsEnvelope>;
  return Array.isArray(candidate.data) && candidate.data.every(isSessionRow);
};

/**
 * HTTP adapter over the signed-in user's own session registry:
 *  - `GET /sessions` → `{ data: [...] }` envelope of active sessions.
 *  - `POST /sessions/revoke-others` → 204 (revokes every session but the current).
 *  - `POST /sessions/revoke-current` → 204 (revokes this session; the server drops the cookie).
 *  - `POST /sessions/switch-organization` → 204 (this session ends and another takes its place).
 */
@injectable()
export class ApiSessionsRepository implements SessionsRepository {
  constructor(@inject("HttpClient") private readonly httpClient: HttpClient) {}

  async list(): Promise<SessionSummary[]> {
    const { data } = await this.httpClient.get(API_ENDPOINTS.IDENTITY.SESSIONS, isSessionsEnvelope);
    return data;
  }

  async revokeOthers(): Promise<void> {
    await this.httpClient.post<undefined, void>(
      API_ENDPOINTS.IDENTITY.SESSIONS_REVOKE_OTHERS,
      undefined,
    );
  }

  async revokeCurrent(budgetMs?: number): Promise<void> {
    await this.httpClient.post<undefined, void>(
      API_ENDPOINTS.IDENTITY.SESSIONS_REVOKE_CURRENT,
      undefined,
      undefined,
      budgetMs === undefined ? undefined : { timeoutMs: budgetMs },
    );
  }

  async switchOrganization(membership: Membership): Promise<void> {
    const body: ApiRequestBody<"iam_switch_organization"> = { membershipId: membership.id };
    const settle = announceCredentialReplacement();
    try {
      await this.httpClient.post<typeof body, void>(
        API_ENDPOINTS.IDENTITY.SWITCH_ORGANIZATION,
        body,
      );
    } catch (error) {
      const isRefusal = error instanceof HttpError && !mayHaveSwitched(error.problem);
      settle(isRefusal ? ReplacementOutcome.REFUSED : ReplacementOutcome.UNKNOWN);
      throw error;
    }
    settle(ReplacementOutcome.DONE);
  }
}
