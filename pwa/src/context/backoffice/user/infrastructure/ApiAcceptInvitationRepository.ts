import { inject, injectable } from "inversify";
import { API_ENDPOINTS } from "@/context/shared/http-client/infrastructure/ApiEndpoints";
import type { ApiRequestBody } from "@/context/shared/http-client/infrastructure/apiContract.generated";
import { HttpError } from "@/context/shared/http-client/domain/HttpError";
import type { HttpClient } from "@/context/shared/http-client/domain/HttpClient";
import { uuidV7 } from "@/context/shared/uuid/infrastructure/uuidV7";
import {
  leftWithoutAccess,
  type CredentialReplacedBody,
} from "@/context/shared/access/infrastructure/sessionNotOpened";
import type { AcceptInvitationCommand } from "../domain/AcceptInvitationCommand";
import type { AcceptInvitationRepository } from "../domain/AcceptInvitationRepository";
import {
  AcceptInvitationOutcomeKind,
  AcceptInvitationProblemType,
  type AcceptInvitationOutcome,
} from "../domain/AcceptInvitationOutcome";
import { oneSessionChangeAtATime } from "@/context/shared/access/infrastructure/sessionChange";

type ProblemOutcomeKind = Exclude<
  AcceptInvitationOutcome["kind"],
  "accepted" | "accepted-without-access" | "validation-error"
>;

const KIND_BY_PROBLEM_TYPE: Readonly<Record<string, ProblemOutcomeKind | undefined>> = {
  [AcceptInvitationProblemType.INVALID_TOKEN]: AcceptInvitationOutcomeKind.INVALID_LINK,
  [AcceptInvitationProblemType.EXISTING_ACCOUNT]: AcceptInvitationOutcomeKind.EXISTING_ACCOUNT,
  [AcceptInvitationProblemType.INVALID_CURRENT_PASSWORD]:
    AcceptInvitationOutcomeKind.CREDENTIAL_REFUSED,
  [AcceptInvitationProblemType.INVALID_CODE]: AcceptInvitationOutcomeKind.CODE_NEEDED,
  [AcceptInvitationProblemType.RATE_LIMITED]: AcceptInvitationOutcomeKind.RATE_LIMITED,
  [AcceptInvitationProblemType.ALREADY_MEMBER]: AcceptInvitationOutcomeKind.ALREADY_MEMBER,
};

/**
 * Maps the accept-invitation HTTP contract to an {@link AcceptInvitationOutcome}:
 *
 *  - 204 → accepted (httpOnly session cookie set server-side).
 *  - 200 → accepted-without-access (accepted; suspended in between, so no session
 *    was opened).
 *  - type `invalid-token` → invalid-link (dead token — routed by type, never the
 *    status alone).
 *  - type `validation-failed` → validation-error (the password failed policy).
 *  - types `invitation-for-existing-account`, `invalid-current-password`,
 *    `invalid-second-factor-code`, `rate-limited` and `user-already-member` → the
 *    outcome each names.
 *  - anything else (403/401 origin/CSRF rejection, transport fault) → rethrow;
 *    it is not an accept outcome.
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
export class ApiAcceptInvitationRepository implements AcceptInvitationRepository {
  constructor(@inject("HttpClient") private readonly httpClient: HttpClient) {}

  async accept(command: AcceptInvitationCommand): Promise<AcceptInvitationOutcome> {
    const request = this.toRequest(command);
    try {
      const body = await oneSessionChangeAtATime(() =>
        this.httpClient.post<typeof request, CredentialReplacedBody>(
          API_ENDPOINTS.BACKOFFICE.INVITATIONS.ACCEPT,
          request,
          undefined,
          { headers: { "X-CSRF-Token": uuidV7() } },
        ),
      );
      return {
        kind: leftWithoutAccess(body)
          ? AcceptInvitationOutcomeKind.ACCEPTED_WITHOUT_ACCESS
          : AcceptInvitationOutcomeKind.ACCEPTED,
      };
    } catch (error) {
      if (error instanceof HttpError) {
        return this.toOutcome(error);
      }
      throw error;
    }
  }

  private toRequest(command: AcceptInvitationCommand): ApiRequestBody<"iam_invitation_accept"> {
    if ("password" in command) {
      return { token: command.token, password: command.password };
    }
    const code = command.code?.trim();
    return {
      token: command.token,
      currentPassword: command.currentPassword,
      ...(code ? { code } : {}),
    };
  }

  private toOutcome(error: HttpError): AcceptInvitationOutcome {
    const { problem } = error;
    if (problem.type === AcceptInvitationProblemType.VALIDATION_FAILED) {
      return {
        kind: AcceptInvitationOutcomeKind.VALIDATION_ERROR,
        violations: problem.violations ?? [],
      };
    }
    const kind = KIND_BY_PROBLEM_TYPE[problem.type];
    if (kind !== undefined) {
      return { kind };
    }
    throw error;
  }
}
