/** Why somebody who did not ask to is at the sign-in page, as its `reason` parameter says it. */
export const SignInReason = {
  /** A change of organization got no answer, and the browser was left without a session. */
  ACCESS_UNCONFIRMED: "access-unconfirmed",
} as const;
