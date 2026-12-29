import {
  claimDeparture,
  DepartureReason,
  releaseDeparture,
  subscribeToDeparture,
} from "../application/departure";
import { hardNavigate, type HardNavigationFailure } from "./hardNavigate";

/** A sign-out between the click and the moment its navigation is known to have left or stayed. */
export interface SignOutDeparture {
  /**
   * Leave for `url`, once the revoke has settled. `onStayed` is told why the document is still
   * here; the departure this sign-out owns is released after it returns.
   */
  leave(url: string, onStayed: (failure: HardNavigationFailure) => void): void;
  /** The user is not leaving after all: the departure this sign-out owns is released. */
  stay(): void;
}

/**
 * Start a sign-out's departure: call it on the click, before the revoke.
 *
 * The claim is taken here, ahead of the revoke, because the revoke drops the session cookie and
 * everything already in flight then answers 401 — and the transport bounces a 401 to "session
 * expired" unless a departure is already claimed.
 *
 * The claim may be held by somebody else at the click: an expiry bounce or a credential-replaced
 * reload that is still pending. The sign-out does not give up on it. Whenever that holder lets go —
 * its navigation ran out its budget while the revoke was outstanding, or this sign-out took the
 * document from it — the departure passes to the sign-out in the same turn, so no 401 can claim it
 * in between and send a user who asked to sign out to "session expired". It stops listening once its
 * own navigation has reported: a claim taken after that would have nothing left to release it.
 *
 * Only what was won is released, and only the holder releases.
 */
export function beginSignOutDeparture(): SignOutDeparture {
  let owned = claimDeparture(DepartureReason.SIGN_OUT);

  const stopWaiting = subscribeToDeparture((reason) => {
    if (reason !== null || owned) return;
    owned = claimDeparture(DepartureReason.SIGN_OUT);
  });

  return {
    stay() {
      stopWaiting();
      if (owned) releaseDeparture();
    },
    leave(url, onStayed) {
      hardNavigate(url, (failure) => {
        stopWaiting();
        try {
          onStayed(failure);
        } finally {
          if (owned) releaseDeparture();
        }
      });
    },
  };
}
