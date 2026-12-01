/**
 * What is submitted to reset a password: the opaque reset token read verbatim
 * from the emailed link and the new plaintext password. The token is never
 * parsed, split, stored, or rendered; the password is never stored.
 *
 * `code` is the second step of an identity holding an enabled second factor: the
 * link alone never bypasses it, so the API answers `second-factor-required` and the
 * form repeats the same token and password with the code.
 */
export interface ResetPasswordCommand {
  token: string;
  password: string;
  code?: string;
}
