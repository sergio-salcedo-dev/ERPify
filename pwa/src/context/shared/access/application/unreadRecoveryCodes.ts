/**
 * Whether this page was given recovery codes that nobody has said they saved. They are shown once, so nothing the page
 * does may take them away before that: a sign-out stops instead.
 *
 * Module memory only: that they exist, never what they are.
 */
let waiting = false;

export function recoveryCodesIssued(): void {
  waiting = true;
}

export function recoveryCodesRead(): void {
  waiting = false;
}

export function recoveryCodesWaitToBeRead(): boolean {
  return waiting;
}
