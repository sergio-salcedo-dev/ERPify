/** The sign-out sent nothing: the page holds recovery codes that would be lost with it. The session goes on. */
export class SignOutWaitsForRecoveryCodes extends Error {
  constructor() {
    super("The sign-out waits until the recovery codes on the page are saved.");
    this.name = "SignOutWaitsForRecoveryCodes";
  }
}
