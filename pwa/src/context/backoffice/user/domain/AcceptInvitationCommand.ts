/** A person nobody knew yet: the account is created with the password they choose. */
export interface AcceptWithNewPassword {
  token: string;
  password: string;
}

/**
 * A person who has an account already, which the invitation adds to the organization: they prove that it is theirs,
 * and nothing of it changes. The code only when the account has two-step verification on.
 */
export interface AcceptWithAccount {
  token: string;
  currentPassword: string;
  code?: string;
}

/**
 * What is submitted to accept an invitation. The token is the opaque one read verbatim from the link: never parsed,
 * split, stored, or rendered; neither password is ever stored.
 */
export type AcceptInvitationCommand = AcceptWithNewPassword | AcceptWithAccount;
