import type { ApiResponseBody } from "@/context/shared/http-client/infrastructure/apiContract.generated";

/**
 * What an endpoint that replaces a credential answers when it opened no session. The three that do share the one
 * shape: a 204 (no body) signed the device in, and a 200 names why it could not.
 */
export type CredentialReplacedBody =
  | ApiResponseBody<
      "identity_reset_password" | "iam_invitation_accept" | "iam_me_change_password",
      200
    >
  | undefined;

const ACCESS_SUSPENDED = "access-suspended";

/** True when the credential was replaced and the person's organization keeps them out. */
export function leftWithoutAccess(body: CredentialReplacedBody): boolean {
  return body?.data?.reason === ACCESS_SUSPENDED;
}
