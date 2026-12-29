"use client";

import { useCallback, useEffect, useMemo, useRef, useState, type ReactNode } from "react";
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
import { AuthContext, AuthStatus, type AuthContextValue } from "./AuthContext";
import { SessionExpiryCurtain } from "./SessionExpiryCurtain";
import {
  isOnACredentialPage,
  isPageKept,
  reloadForMovedSession,
  waitsForThePerson,
} from "@/context/shared/navigation/infrastructure/movedSession";
import {
  lastCredentialReplacement,
  mayBeTheSessionBefore,
  rememberCredentialReplacement,
  watchCredentialReplacedElsewhere,
} from "@/context/shared/navigation/infrastructure/credentialReplacement";
import {
  onSessionLeftBehind,
  rememberSessionTag,
} from "@/context/shared/http-client/infrastructure/sessionTag";
import { endHeldMove, noteSessionGone } from "@/context/shared/navigation/application/heldMove";
import { worksElsewhere } from "../../domain/memberships";
import { clearSessionRedeemed } from "../redeemedSession";
import { SignOutWaitsForRecoveryCodes } from "../../domain/SignOutWaitsForRecoveryCodes";

const IDENTITY_REPOSITORY_KEY = "IdentityRepository";
const SESSIONS_REPOSITORY_KEY = "SessionsRepository";

/**
 * What one `/me` probe established. Separate fields rather than `Session | null` so the
 * catch cannot collapse "no live session", "the server could not decide" and "no decision
 * reached us" into one value again.
 */
type Probe = {
  session: Session | null;
  unavailable: boolean;
  decided: boolean;
  /** The last replaced credential known of when it was asked, so the answer speaks for that one and those before. */
  seen: number | null;
};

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
  const sessionRef = useRef(session);
  useEffect(() => {
    sessionRef.current = session;
  }, [session]);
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
    let seen = lastCredentialReplacement();
    try {
      let identity = await identityRepository.me();
      if (identity === null && (await mayBeTheSessionBefore())) {
        seen = lastCredentialReplacement();
        identity = await identityRepository.me();
      }
      return {
        session: identity ? sessionFromIdentity(identity) : null,
        unavailable: false,
        decided: true,
        seen,
      };
    } catch (error) {
      // The adapter already maps 401 to null and a 502/503/504 to
      // IdentityUnavailableError: an outage, not a missing session. Any other
      // failure (network, malformed body) decided nothing; `applyProbe` reads it.
      return {
        session: null,
        unavailable: error instanceof IdentityUnavailableError,
        decided: false,
        seen,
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
  //
  // The session tag is remembered here and nowhere earlier: an answer that is read and not adopted belongs to another
  // session than the page shows, and its tag would let this page act in that one.
  const applyProbe = useCallback((probe: Probe): void => {
    if (probe.decided) {
      rememberSessionTag(probe.session?.user.sessionTag);
      rememberCredentialReplacement(probe.seen, probe.session !== null);
      endHeldMove();
    }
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

  const revalidate = useCallback(async (): Promise<boolean> => {
    const ticket = probeSeqRef.current;
    const probe = await resolveSession();
    if (!probe.decided || ticket !== probeSeqRef.current) return false;
    // Asking may be what found that the session moved: whatever the answer, it is not for the page that is kept.
    if (waitsForThePerson()) return false;
    const held = sessionRef.current;
    if (held && !isOnACredentialPage()) {
      if (probe.session && worksElsewhere(held.user, probe.session.user)) {
        reloadForMovedSession();
        return false;
      }
      // Without a session the guard takes the page away, and what somebody typed on it. It keeps what it already shows
      // and gets nothing more: the server refuses whatever is asked from it.
      if (!probe.session && isPageKept(reloadForMovedSession)) {
        noteSessionGone();
        return false;
      }
    }
    applyProbe(probe);
    return true;
  }, [resolveSession, applyProbe]);

  const isSignedIn = session !== null;
  useEffect(() => {
    if (!isSignedIn) return;
    return watchCredentialReplacedElsewhere(async () => !waitsForThePerson() && revalidate());
  }, [isSignedIn, revalidate]);

  useEffect(() => onSessionLeftBehind(() => void refresh()), [refresh]);

  // A sign-in starts a session of its own, so whatever the previous one was opened by is not its to inherit.
  const login = useCallback((): Promise<Session | null> => {
    clearSessionRedeemed();
    return refresh();
  }, [refresh]);

  const logout = useCallback(
    async (budgetMs?: number): Promise<void> => {
      probeSeqRef.current += 1;
      try {
        await sessionsRepository.revokeCurrent(budgetMs);
        clearSessionRedeemed();
        setSession(null);
        setUnavailableAt(null);
      } catch (error) {
        // The browser may still hold a session that works, so the page does not go on as if it had none.
        if (!(error instanceof SignOutWaitsForRecoveryCodes)) {
          telemetry.warn("Failed to revoke the session on sign-out", {
            scope: apiScope("sessions-revoke-current"),
            cause: error,
          });
        }
        throw error;
      } finally {
        // Again on settling: a probe started while the revoke was in flight read a session
        // this sign-out is ending.
        probeSeqRef.current += 1;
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
    () => ({ status, session, login, refresh, revalidate, logout, override }),
    [status, session, login, refresh, revalidate, logout, override],
  );

  return (
    <AuthContext.Provider value={value}>
      <SessionExpiryCurtain>{children}</SessionExpiryCurtain>
    </AuthContext.Provider>
  );
}
