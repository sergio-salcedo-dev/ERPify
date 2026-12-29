import type { ApiResponseBody } from "@/context/shared/http-client/infrastructure/apiContract.generated";

/**
 * What an endpoint that replaces a credential answers when it opened no session. The three that do share the one
 * shape: a 200 names why it could not. A 204 (no body) signed the device in, or failed to for a cause the server keeps
 * to itself, which `/me` tells apart.
 */
export type CredentialReplacedBody =
  | ApiResponseBody<
      "identity_reset_password" | "iam_invitation_accept" | "iam_me_change_password",
      200
    >
  | undefined;

const ACCESS_SUSPENDED = "access-suspended";

/**
 * True when the credential was replaced and the person's organization keeps them out. Confirming a second factor always
 * answers a body, for the recovery codes in it, and its `reason` is null where the others answer 204.
 */
export function leftWithoutAccess(
  body: CredentialReplacedBody | { data: { reason: string | null } },
): boolean {
  return body?.data?.reason === ACCESS_SUSPENDED;
}
