/**
 * How long the server is given to confirm a sign-out, from the moment the sign-out has its turn. The transport and the
 * repository hold it.
 */
const BUDGET_MS = 3_000;

/** The server's budget is spent by then, so a sign-out still unsettled is one that waits for its turn. */
export const SIGN_OUT_WAITS_AFTER_MS = BUDGET_MS + 500;

/**
 * Signs out, and calls `onWaiting` once it is known to wait for another change of the session, which can take as long
 * as that change takes.
 */
export function signOutInTime(
  logout: (budgetMs: number) => Promise<void>,
  onWaiting: () => void,
): Promise<void> {
  const waits = setTimeout(onWaiting, SIGN_OUT_WAITS_AFTER_MS);
  return logout(BUDGET_MS).finally(() => clearTimeout(waits));
}
