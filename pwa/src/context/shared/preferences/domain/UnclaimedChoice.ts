/**
 * Whether this browser holds a choice made with nobody signed in that no account has taken.
 *
 * What a browser shows outlives a session and is shared by whoever uses it, so on its own it does not
 * say whose choice it was. Whoever takes an unclaimed one claims it before storing it, whatever comes of
 * the write, so it never reaches the account of somebody else after them.
 */
export interface UnclaimedChoice {
  isUnclaimed(): boolean;
  markUnclaimed(): void;
  claim(): void;
}
