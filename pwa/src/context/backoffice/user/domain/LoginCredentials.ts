/**
 * What is submitted to the session sign-in endpoint. The password is never stored. `code` is the second step of an
 * identity holding an enabled second factor — an authenticator code or a recovery code — sent in the SAME request as
 * the credential it follows, because the API keeps no half-finished sign-in: the form holds the email and password in
 * its own memory and repeats them with the code.
 */
export interface LoginCredentials {
  email: string;
  password: string;
  code?: string;
}
