import { SESSION_CHANGE_BUSY } from "@/context/shared/http-client/domain/HttpClient";
import { HttpError } from "@/context/shared/http-client/domain/HttpError";
import { SignOutWaitsForRecoveryCodes } from "../domain/SignOutWaitsForRecoveryCodes";

/** Why `logout()` rejected, for whichever surface asked for it to say what the person can do. */
export const NotSignedOut = {
  /** No answer: the session may be over or not. */
  UNCONFIRMED: "unconfirmed",
  /** Another change of the session did not end in time. Nothing was sent. */
  BUSY: "busy",
  /** The server answered, and not that the session is over. */
  NOT_BY_THE_SERVER: "not-by-the-server",
  /** The page holds recovery codes nobody has saved. Nothing was sent. */
  CODES_UNREAD: "codes-unread",
} as const;
export type NotSignedOut = (typeof NotSignedOut)[keyof typeof NotSignedOut];

export function whyNotSignedOut(error: unknown): NotSignedOut {
  if (error instanceof SignOutWaitsForRecoveryCodes) return NotSignedOut.CODES_UNREAD;
  if (!(error instanceof HttpError)) return NotSignedOut.UNCONFIRMED;
  if (error.problem.type === SESSION_CHANGE_BUSY) return NotSignedOut.BUSY;
  // Any status came from the server, so the connection is not the cause.
  return error.problem.status > 0 ? NotSignedOut.NOT_BY_THE_SERVER : NotSignedOut.UNCONFIRMED;
}
