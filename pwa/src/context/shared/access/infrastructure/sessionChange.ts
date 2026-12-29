const LOCK = "erpify:session-change";

let last: Promise<unknown> = Promise.resolve();

/**
 * Runs whatever gives the browser another session cookie, or takes it away, one at a time.
 *
 * Side by side, two of them leave with the same cookie and the last answer decides what the browser keeps. A sign-out
 * pressed while a password change is on its way would end the session it left with, and the answer of the change would
 * leave a live one behind a page that says "signed out".
 *
 * Every call that replaces the cookie registers itself by being sent through here, in the repository that sends it: a
 * change of organization as much as a new password. That is all a sign-out needs to wait for it.
 *
 * The cookie is shared by every tab, so the lock is the browser's where there is one. Without it the queue is this
 * page's.
 */
export function oneSessionChangeAtATime<T>(change: () => Promise<T>): Promise<T> {
  const locks = globalThis.navigator?.locks;
  if (locks !== undefined) return locks.request(LOCK, change) as Promise<T>;
  const turn = last.then(change);
  last = turn.catch(() => undefined);
  return turn;
}
