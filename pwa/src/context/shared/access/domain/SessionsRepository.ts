import type { Membership } from "./Identity";
import type { SessionSummary } from "./SessionSummary";

/**
 * Port for the signed-in user's own session registry. The adapter owns the HTTP
 * calls; callers depend on this domain contract (DIP).
 */
export interface SessionsRepository {
  /** The user's active sessions, current one flagged. */
  list(): Promise<SessionSummary[]>;
  /** Revoke every session except the current one. */
  revokeOthers(): Promise<void>;
  /**
   * Revoke the current session (sign out this device); the server also drops the cookie. It resolves only once the
   * server said that the cookie of this browser opens no session, and rejects when it did not say so. It waits first for any
   * other change of session under way, and sends nothing while recovery codes wait to be saved
   * (`SignOutWaitsForRecoveryCodes`).
   *
   * `budgetMs` is how long the caller is prepared to wait for the server to answer, from its turn on. It is a
   * number rather than a transport option so this port keeps speaking in intent: the adapter
   * decides what "give up" means over HTTP. Omitted, the adapter's own default applies.
   */
  revokeCurrent(budgetMs?: number): Promise<void>;
  /**
   * Go on in another of the person's own organizations. The session this document was drawn for ends, so once this
   * resolves the document has to be loaded again.
   */
  switchOrganization(membership: Membership): Promise<void>;
}
