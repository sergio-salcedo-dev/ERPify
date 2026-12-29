import { inject, injectable } from "inversify";
import { API_ENDPOINTS } from "@/context/shared/http-client/infrastructure/ApiEndpoints";
import type {
  ApiRequestBody,
  ApiResponseBody,
} from "@/context/shared/http-client/infrastructure/apiContract.generated";
import type { Tolerant } from "@/context/shared/http-client/infrastructure/Tolerant";
import { HttpError } from "@/context/shared/http-client/domain/HttpError";
import { HttpStatus } from "@/context/shared/http-client/domain/HttpStatus";
import type { HttpClient, ResponseGuard } from "@/context/shared/http-client/domain/HttpClient";
import { rememberSessionTag } from "@/context/shared/http-client/infrastructure/sessionTag";
import { markCredentialReplaced } from "@/context/shared/navigation/infrastructure/credentialReplacement";
import { UserStatus } from "../domain/UserStatus";
import { ALL_PERMISSIONS, type HeldPermission, type Permission } from "../domain/Permission";
import type { Identity, Membership } from "../domain/Identity";
import { IdentityUnavailableError } from "../domain/IdentityUnavailableError";
import {
  PasswordChange,
  type ChangePasswordCommand,
  type IdentityRepository,
} from "../domain/IdentityRepository";
import {
  leftWithoutAccess,
  type CredentialReplacedBody,
} from "@/context/shared/access/infrastructure/sessionNotOpened";
import { passwordProofBody } from "@/context/shared/access/infrastructure/passwordProofBody";
import { oneSessionChangeAtATime } from "./sessionChange";

type MeResponse = Tolerant<
  ApiResponseBody<"iam_me", 200>["data"],
  "hasAvatar" | "secondFactorEnabled" | "memberships" | "chooseOrganization" | "sessionTag"
>;

interface MeEnvelope {
  data: MeResponse;
}

function isOptional(value: unknown, type: "boolean" | "string"): boolean {
  return value === undefined || typeof value === type;
}

function isMembership(value: unknown): value is Membership {
  if (typeof value !== "object" || value === null) return false;
  const candidate = value as Partial<Membership>;
  return (
    typeof candidate.id === "string" &&
    typeof candidate.organizationName === "string" &&
    typeof candidate.active === "boolean"
  );
}

function isMeResource(value: unknown): value is MeResponse {
  if (typeof value !== "object" || value === null) return false;
  const candidate = value as Partial<MeResponse>;
  return (
    typeof candidate.id === "string" &&
    typeof candidate.email === "string" &&
    Array.isArray(candidate.roles) &&
    candidate.roles.every((role) => typeof role === "string") &&
    Array.isArray(candidate.permissions) &&
    candidate.permissions.every((permission) => typeof permission === "string") &&
    isOptional(candidate.hasAvatar, "boolean") &&
    isOptional(candidate.secondFactorEnabled, "boolean") &&
    (candidate.memberships === undefined ||
      (Array.isArray(candidate.memberships) && candidate.memberships.every(isMembership))) &&
    isOptional(candidate.chooseOrganization, "boolean") &&
    isOptional(candidate.sessionTag, "string")
  );
}

const isMeEnvelope: ResponseGuard<MeEnvelope> = (body): body is MeEnvelope => {
  if (typeof body !== "object" || body === null) return false;
  return isMeResource((body as Partial<MeEnvelope>).data);
};

const KNOWN_PERMISSIONS = new Set<string>(ALL_PERMISSIONS);

/** The statuses by which the server — or a gateway in front of it — says it cannot decide. */
const UNDECIDED_STATUSES = new Set<number>([
  HttpStatus.BAD_GATEWAY,
  HttpStatus.SERVICE_UNAVAILABLE,
  HttpStatus.GATEWAY_TIMEOUT,
]);

/**
 * The API publishes the whole installation's vocabulary (bank, bankAccount, audit…), of which this console
 * declares only the slice it gates on. Anything it cannot name is dropped rather than widening the session
 * type: a permission nothing gates on cannot change what renders, so keeping it would buy nothing and cost
 * the type its meaning.
 */
function knownPermissionsOf(permissions: string[]): HeldPermission[] {
  return permissions.filter((permission): permission is Permission =>
    KNOWN_PERMISSIONS.has(permission),
  );
}

/**
 * HTTP adapter over the signed-in identity: reads it from the gated `/me` endpoint and
 * changes its credential through `POST /me/password`.
 *
 * `me()`:
 *
 *  - 200 → the live identity. A 200 is only returned for an admitted session, so
 *    the user is ACTIVE by construction. Roles are the backend names, stored
 *    verbatim; permissions are the set the API derives from them, narrowed to the
 *    ones this client declares (anything else — the wildcard included — is dropped).
 *  - 401 (`session-expired`) → no live session → null.
 *  - 502, 503 or 504, whatever its `type` → `IdentityUnavailableError` carrying the
 *    `HttpError` as `cause`. The session store's own `service-unavailable` and a
 *    gateway's bare 502/503/504 mean the same thing to the user: nobody can tell
 *    whether they are signed in, and the sign-in form sits behind the same gateway,
 *    so it would be refused by the same outage.
 *
 * Any other failure (network / client timeout / malformed body / another 5xx)
 * propagates unchanged so the caller can distinguish "no session" from "could not
 * reach the server". A client-side timeout or network error carries status 0, so
 * it never reads as a gateway's answer.
 *
 * The set is a rendering convenience only: every route enforces its own authorization server-side, so a
 * tampered session gains nothing beyond seeing controls that then fail.
 */
@injectable()
export class ApiIdentityRepository implements IdentityRepository {
  constructor(@inject("HttpClient") private readonly httpClient: HttpClient) {}

  async me(): Promise<Identity | null> {
    try {
      const { data } = await this.httpClient.get(API_ENDPOINTS.IDENTITY.ME, isMeEnvelope);
      rememberSessionTag(data.sessionTag);
      return {
        id: data.id,
        email: data.email,
        status: UserStatus.ACTIVE,
        roles: [...data.roles],
        permissions: knownPermissionsOf(data.permissions),
        hasAvatar: data.hasAvatar,
        secondFactorEnabled: data.secondFactorEnabled,
        memberships: data.memberships,
        chooseOrganization: data.chooseOrganization,
      };
    } catch (error) {
      if (error instanceof HttpError && error.problem.status === HttpStatus.UNAUTHORIZED) {
        return null;
      }
      if (error instanceof HttpError && UNDECIDED_STATUSES.has(error.problem.status)) {
        throw new IdentityUnavailableError({ cause: error });
      }
      throw error;
    }
  }

  /**
   * The 204 carries no body, so no response guard applies. Failures propagate as the
   * transport's `HttpError`: the caller distinguishes them by the problem `type`, which
   * is the contract — a wrong current password is a 403, not a 401, so the transport
   * never mistakes it for an expired session.
   */
  async changePassword(command: ChangePasswordCommand): Promise<PasswordChange> {
    const body: ApiRequestBody<"iam_me_change_password"> = {
      ...passwordProofBody(command),
      newPassword: command.newPassword,
    };
    return oneSessionChangeAtATime(async () => {
      const answer = await this.httpClient.post<typeof body, CredentialReplacedBody>(
        API_ENDPOINTS.IDENTITY.CHANGE_PASSWORD,
        body,
      );
      if (leftWithoutAccess(answer)) return PasswordChange.ACCESS_SUSPENDED;
      markCredentialReplaced();
      return PasswordChange.SIGNED_IN;
    });
  }
}
