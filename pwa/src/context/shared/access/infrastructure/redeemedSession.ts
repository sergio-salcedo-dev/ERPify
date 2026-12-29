/**
 * True from the moment a recovery-secret redemption opens the current session until another sign-in starts, or a
 * sign-out is confirmed: the session provider's `login()` clears it at once and its `logout()` only then, because a
 * sign-out nobody confirmed leaves the session it says something about. A sign-in through any other route (password,
 * reset, invitation) never inherits it. Module memory only — never storage or a URL.
 */
let redeemedSession = false;

export function markSessionRedeemed(): void {
  redeemedSession = true;
}

export function isSessionRedeemed(): boolean {
  return redeemedSession;
}

export function clearSessionRedeemed(): void {
  redeemedSession = false;
}
