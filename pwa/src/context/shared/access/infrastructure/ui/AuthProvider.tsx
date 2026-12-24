"use client";

import {
  createContext,
  useCallback,
  useEffect,
  useMemo,
  useRef,
  useState,
  type ReactNode,
} from "react";
import { usePathname } from "next/navigation";
import type { Session } from "../../domain/Session";
import type { Identity } from "../../domain/Identity";
import type { IdentityRepository } from "../../domain/IdentityRepository";
import { IdentityUnavailableError } from "../../domain/IdentityUnavailableError";
import type { SessionsRepository } from "../../domain/SessionsRepository";
import { UserStatus } from "../../domain/UserStatus";
import { AccessContext } from "../../domain/AccessContext";
import { container } from "@/context/shared/dependency-injection/infrastructure/Container";
import { telemetry } from "@/context/shared/observability/infrastructure";
import { apiScope } from "@/context/shared/observability/domain/TelemetryScope";
import { SessionExpiryCurtain } from "./SessionExpiryCurtain";
import { clearSessionRedeemed } from "../redeemedSession";

const IDENTITY_REPOSITORY_KEY = "IdentityRepository";
const SESSIONS_REPOSITORY_KEY = "SessionsRepository";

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
   * Sign out: revoke the current server-side session (so the server drops its
   * cookie) and clear the in-memory session. The server call is best-effort —
   * the local session is always cleared, so a failed revoke never leaves the
   * user stuck signed in.
   *
   * `budgetMs` caps how long that revoke may take. A caller that goes on to leave the page
   * needs the call to SETTLE, not merely to be best-effort: without a bound it can stay
   * pending for ever, and "never leaves the user stuck signed in" is only true of a promise
   * that resolves.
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

/**
 * What one `/me` probe established. Separate fields rather than `Session | null` so the
 * catch cannot collapse "no live session", "the server could not decide" and "no decision
 * reached us" into one value again.
 */
type Probe = { session: Session | null; unavailable: boolean; decided: boolean };

/** A started probe and the ticket it took; see the provider's docblock. */
type TicketedProbe = { ticket: number; answer: Promise<Probe> };

/**
 * Held in `unavailableAt` once a re-probe has started for a verdict observed elsewhere. No
 * pathname starts with a NUL, so it matches no route: the verdict is no longer bound to the
 * route it was seen on, and returning there before the re-probe answers reads `hydrating`
 * and probes again rather than replaying the old verdict.
 */
const VERDICT_BEING_REPROBED = "\u0000reprobing";

/**
 * Build the session from a resolved identity. A 200 from the gated `/me`
 * endpoint means an admitted, ACTIVE session; the session holds exactly the
 * permissions the endpoint derived from the identity's roles — never more.
 */
function sessionFromIdentity(identity: Identity): Session {
  return {
    user: identity,
    roles: identity.roles,
    permissions: identity.permissions,
    context: AccessContext.BACKOFFICE,
  };
}

/**
 * `/me` never carries `avatarRevision`, so a probed session would otherwise forget that this document has
 * written the avatar and hand its readers the bare URL the document already loaded. The token is carried
 * onto a probed session of the same user, and of that user only.
 */
function keepAvatarRevision(held: Session | null, probed: Session | null): Session | null {
  const revision = held?.user.avatarRevision;
  if (!probed || revision === undefined || held?.user.id !== probed.user.id) return probed;
  return { ...probed, user: { ...probed.user, avatarRevision: revision } };
}

export function AuthProvider({ children }: Readonly<{ children: ReactNode }>) {
  const identityRepository = useMemo(
    () => container.get<IdentityRepository>(IDENTITY_REPOSITORY_KEY),
    [],
  );
  const sessionsRepository = useMemo(
    () => container.get<SessionsRepository>(SESSIONS_REPOSITORY_KEY),
    [],
  );

  // SSR and first client paint render with no session and `hydrating` status, so
  // no protected content can flash before `/me` resolves. `hydrated` flips once
  // the probe (or a login re-probe) has settled.
  const [session, setSession] = useState<Session | null>(null);
  const [hydrated, setHydrated] = useState(false);
  // The route an unavailable verdict was observed on (or VERDICT_BEING_REPROBED once a re-probe
  // for it started elsewhere), or null when the last probe decided. Bound to the route rather than
  // a boolean because this provider is mounted once for the whole app and its cold probe runs only
  // on mount: a boolean would outlive the outage and bounce every later client navigation back to
  // maintenance.
  const [unavailableAt, setUnavailableAt] = useState<string | null>(null);
  // Read by `applyProbe`, which must not re-create on every verdict change.
  const unavailableAtRef = useRef(unavailableAt);
  useEffect(() => {
    unavailableAtRef.current = unavailableAt;
  }, [unavailableAt]);

  // Outside the App Router `usePathname()` is null; that is still one route.
  const route = usePathname() ?? "";
  const routeRef = useRef(route);
  useEffect(() => {
    routeRef.current = route;
  }, [route]);

  // The ticket of the most recently started probe or sign-out; see the provider's docblock.
  const probeSeqRef = useRef(0);
  // The most recently started probe, so a superseded `login()` can wait for the one that won.
  const latestProbeRef = useRef<TicketedProbe | null>(null);

  const resolveSession = useCallback(async (): Promise<Probe> => {
    try {
      const identity = await identityRepository.me();
      return {
        session: identity ? sessionFromIdentity(identity) : null,
        unavailable: false,
        decided: true,
      };
    } catch (error) {
      // The adapter already maps 401 to null and a 502/503/504 to
      // IdentityUnavailableError: an outage, not a missing session. Any other
      // failure (network, malformed body) decided nothing; `applyProbe` reads it.
      return {
        session: null,
        unavailable: error instanceof IdentityUnavailableError,
        decided: false,
      };
    }
  }, [identityRepository]);

  const startProbe = useCallback((): TicketedProbe => {
    probeSeqRef.current += 1;
    const started = { ticket: probeSeqRef.current, answer: resolveSession() };
    latestProbeRef.current = started;
    return started;
  }, [resolveSession]);

  /** Runs one probe and answers `null` when a later probe or sign-out has superseded it. */
  const sequencedProbe = useCallback(async (): Promise<Probe | null> => {
    const { ticket, answer } = startProbe();
    const probe = await answer;
    return ticket === probeSeqRef.current ? probe : null;
  }, [startProbe]);

  /**
   * The session of whichever probe holds the latest ticket once it answers, or `null` when a
   * sign-out holds it. Loops because another probe may start while the awaited one is in flight.
   */
  const winningSession = useCallback(async (): Promise<Session | null> => {
    for (;;) {
      const latest = latestProbeRef.current;
      if (latest?.ticket !== probeSeqRef.current) return null;
      const probe = await latest.answer;
      if (latest.ticket === probeSeqRef.current) return probe.session;
    }
  }, []);

  // Stamped with the route current when the probe ANSWERED, not when it started. A probe that
  // decided nothing while an outage is known keeps that outage; see the provider's docblock.
  const applyProbe = useCallback((probe: Probe): void => {
    const outageKnown = unavailableAtRef.current !== null;
    const unavailable = probe.unavailable || (!probe.decided && outageKnown);
    setSession((held) => keepAvatarRevision(held, probe.session));
    setUnavailableAt(unavailable ? routeRef.current : null);
    setHydrated(true);
  }, []);

  useEffect(() => {
    let active = true;
    sequencedProbe().then((probe) => {
      if (!active || probe === null) return;
      applyProbe(probe);
    });
    return () => {
      active = false;
    };
  }, [sequencedProbe, applyProbe]);

  // An unavailable verdict observed on another route is stale. Re-probe once the
  // user has moved, exactly as a cold load of the new route would — never on a timer.
  const staleVerdict = unavailableAt !== null && unavailableAt !== route;
  // Unbound during render rather than in the effect, so a child's effect never reads the old
  // verdict on the route it was seen on while the re-probe for it is still in flight.
  if (staleVerdict && unavailableAt !== VERDICT_BEING_REPROBED) {
    setUnavailableAt(VERDICT_BEING_REPROBED);
  }
  useEffect(() => {
    if (!staleVerdict) return;
    let active = true;
    sequencedProbe().then((probe) => {
      if (!active || probe === null) return;
      applyProbe(probe);
    });
    return () => {
      active = false;
    };
  }, [staleVerdict, route, sequencedProbe, applyProbe]);

  const refresh = useCallback(async (): Promise<Session | null> => {
    const probe = await sequencedProbe();
    if (probe === null) return winningSession();
    applyProbe(probe);
    return probe.session;
  }, [sequencedProbe, applyProbe, winningSession]);

  // A sign-in starts a session of its own, so whatever the previous one was opened by is not its to inherit.
  const login = useCallback((): Promise<Session | null> => {
    clearSessionRedeemed();
    return refresh();
  }, [refresh]);

  const logout = useCallback(
    async (budgetMs?: number): Promise<void> => {
      clearSessionRedeemed();
      probeSeqRef.current += 1;
      try {
        await sessionsRepository.revokeCurrent(budgetMs);
      } catch (error) {
        // Best-effort: the gate 401s the stale session on its next use regardless,
        // so a failed server-side revoke must never trap the user signed in.
        telemetry.warn("Failed to revoke the session on sign-out", {
          scope: apiScope("sessions-revoke-current"),
          cause: error,
        });
      } finally {
        // Again on settling: a probe started while the revoke was in flight read a session
        // this sign-out is ending, and the local session is always cleared.
        probeSeqRef.current += 1;
        setSession(null);
        setUnavailableAt(null);
        setHydrated(true);
      }
    },
    [sessionsRepository],
  );

  const override = useCallback(
    (patch: Omit<Partial<Session>, "user"> & { user?: Partial<Identity> }): void => {
      setSession((base) => {
        if (!base) return base;
        const user: Identity = { ...base.user, ...patch.user };
        return {
          ...base,
          ...patch,
          user,
          roles: patch.roles ?? user.roles,
          permissions: patch.permissions ?? user.permissions,
        };
      });
    },
    [],
  );

  // Derived during render rather than reset in an effect: a child's effects run
  // before this provider's, so a guard would already have redirected on the stale
  // verdict by the time an effect here flipped the status back to `hydrating`.
  const status = useMemo<AuthStatus>(() => {
    if (!hydrated) return AuthStatus.HYDRATING;
    if (unavailableAt !== null) {
      return unavailableAt === route ? AuthStatus.UNAVAILABLE : AuthStatus.HYDRATING;
    }
    return session?.user.status === UserStatus.ACTIVE
      ? AuthStatus.AUTHENTICATED
      : AuthStatus.UNAUTHENTICATED;
  }, [hydrated, unavailableAt, route, session]);

  const value = useMemo<AuthContextValue>(
    () => ({ status, session, login, refresh, logout, override }),
    [status, session, login, refresh, logout, override],
  );

  return (
    <AuthContext.Provider value={value}>
      <SessionExpiryCurtain>{children}</SessionExpiryCurtain>
    </AuthContext.Provider>
  );
}
