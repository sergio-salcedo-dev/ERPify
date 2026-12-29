import { HttpError } from "@/context/shared/http-client/domain/HttpError";
import { SESSION_CHANGE_BUSY } from "@/context/shared/http-client/domain/HttpClient";
import { holdCredentialReplacementReload } from "@/context/shared/navigation/infrastructure/credentialReplacement";
import { uuidV7 } from "@/context/shared/uuid/infrastructure/uuidV7";

const LOCK = "erpify:session-change";

/** A little over the budget of one request, so whoever waits outlasts the change in front. */
export const SESSION_CHANGE_WAIT_MS = 35_000;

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
 *
 * The wait for its turn has an end: it rejects with `session-change-busy`, having sent nothing, and `change` never runs
 * afterwards.
 *
 * Until `change` settles, a request of this page that is refused as signed out does not take the page away: the answer
 * of the change may be what tells the reason. So `change` marks the credential as replaced itself, before it returns.
 */
export async function oneSessionChangeAtATime<T>(change: () => Promise<T>): Promise<T> {
  const release = holdCredentialReplacementReload();
  const wait = new AbortController();
  const timer = setTimeout(() => wait.abort(), SESSION_CHANGE_WAIT_MS);
  const start = (): Promise<T> => {
    clearTimeout(timer);
    return change();
  };
  try {
    return await inTurn(start, wait.signal);
  } catch (error) {
    // Its turn stops the clock, so past it nothing was sent.
    throw wait.signal.aborted ? busy() : error;
  } finally {
    clearTimeout(timer);
    release();
  }
}

function inTurn<T>(start: () => Promise<T>, signal: AbortSignal): Promise<T> {
  const locks = globalThis.navigator?.locks;
  if (locks !== undefined) return locks.request(LOCK, { signal }, start) as Promise<T>;
  const turn = last.then(() => {
    signal.throwIfAborted();
    return start();
  });
  last = turn.catch(() => undefined);
  const givenUp = new Promise<never>((_, reject) => {
    signal.addEventListener("abort", () => reject(signal.reason), { once: true });
  });
  return Promise.race([turn, givenUp]);
}

function busy(): HttpError {
  return new HttpError({
    type: SESSION_CHANGE_BUSY,
    title: "Another change to your account is still in progress",
    status: 0,
    detail: "Nothing was sent. Try again in a moment.",
    instance: uuidV7(),
    "correlation-id": uuidV7(),
  });
}
