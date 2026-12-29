"use client";

import { createContext } from "react";
import type { Identity } from "../../domain/Identity";
import type { Session } from "../../domain/Session";

/**
 * Identity must be resolved before authorization is evaluated. Until the cold
 * `/me` probe resolves, the provider is `hydrating` and guards render nothing —
 * no protected UI is shown on the strength of a default. Once resolved, an ACTIVE
 * session is `authenticated`; no live session (401) or any other failure
 * (network, client timeout, malformed body, another 5xx) is `unauthenticated`, unless an
 * outage is already known (below). There is no seeded default and no auto-admin.
 *
 * `unavailable` is the server, or a gateway in front of it, saying it cannot decide (502/503/504):
 * the session store is unreachable, so sending the user to sign in would land them on a form the
 * same outage refuses. The verdict holds only for the route it was observed on — the provider
 * outlives client navigations, so on the next route it reads `hydrating` again until a fresh probe
 * answers.
 *
 * Once an outage is known, only an answer ends it: a 200 or a 401 decides, while a probe that got
 * no decision — a network error, a client timeout, a malformed body — keeps the visitor on the
 * outage instead of signing them out. The gateway that just reported the outage is the likeliest
 * reason that probe went unanswered, and the sign-in form sits behind it too.
 *
 * Probes are sequenced: the cold probe, a per-route re-probe and `login()`/`refresh()` each take a
 * ticket when they START, and only the most recently started one may apply its answer.
 * A slow cold probe answering 503 after a completed `login()` would otherwise sign the
 * user out of the session they just obtained. `logout()` takes a ticket too, so an
 * answer still in flight when the user signs out cannot sign them back in.
 */
export const AuthStatus = {
  HYDRATING: "hydrating",
  AUTHENTICATED: "authenticated",
  UNAUTHENTICATED: "unauthenticated",
  UNAVAILABLE: "unavailable",
} as const;
export type AuthStatus = (typeof AuthStatus)[keyof typeof AuthStatus];

export interface AuthContextValue {
  status: AuthStatus;
  session: Session | null;
  /**
   * Re-resolve the session from `/me` after a successful sign-in (the 204 has
   * already set the httpOnly session cookie). Never accepts a fabricated
   * identity — the server is the single source of truth.
   *
   * It resolves to the session the probe produced, because the caller cannot
   * otherwise tell an authenticated provider from one the probe never
   * confirmed. `null` conflates "no live session" with "could not tell", and
   * deliberately so: neither is grounds to announce a sign-in, so the caller's
   * move is the same for both. When a probe started later (another `login()`, a
   * re-probe) supersedes this one, its own answer is discarded and it resolves to the
   * session the winning probe produced instead — the provider's status is the winner's
   * to decide, and the caller must read that decision rather than a stale `null` it
   * would take for a failed sign-in. That session may itself be `null` — the winning probe
   * found no live session, or could not tell — and a winning `logout()` always yields `null`.
   */
  login: () => Promise<Session | null>;
  /**
   * Re-resolve the session from `/me` on the current route, with the same sequencing and
   * resolution as `login()`. It is the retry for an `unavailable` verdict on a route the
   * visitor stays on: that verdict is bound to its route, so without a navigation nothing
   * else would ask again.
   */
  refresh: () => Promise<Session | null>;
  /**
   * Ask `/me` again without putting anything at risk: only an answer that decides is applied, so a network failure or
   * an outage leaves the person signed in where they are. An answer about another organization, or another person, than
   * the page was drawn for loads the page again instead of renaming it over old data. Any other probe, sign-in or
   * sign-out that starts meanwhile wins over this one.
   *
   * Resolves to whether the session this page shows is now the browser's. `false` means that nothing was learnt, or that
   * the page is to be loaded again.
   */
  revalidate: () => Promise<boolean>;
  /**
   * Sign out: revoke the current server-side session (so the server drops its
   * cookie) and clear the in-memory session. It rejects, and clears nothing, when the server did
   * not confirm it: the browser may still hold a live session, and on a shared computer a page that
   * says "signed out" over one hands it to whoever comes next.
   *
   * It always settles, so a caller needs no clock of its own: the wait for another change of session ends by itself, and
   * so does every request. `whyNotSignedOut()` tells the reasons for a rejection apart.
   *
   * `budgetMs` caps how long the server may take, counted from the moment any other change of session is over.
   */
  logout: (budgetMs?: number) => Promise<void>;
  /**
   * Partial override of the in-memory session: the dev switcher's role/status/permissions, and the one fact
   * a surface has itself just changed and `/me` also carries (`hasAvatar`), so a return to that surface does
   * not seed the answer the server gave before the write.
   */
  override: (patch: Omit<Partial<Session>, "user"> & { user?: Partial<Identity> }) => void;
}

export const AuthContext = createContext<AuthContextValue | null>(null);
