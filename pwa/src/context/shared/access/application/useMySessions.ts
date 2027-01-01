"use client";

import { useCallback, useEffect, useRef, useState } from "react";
import { container } from "@/context/shared/dependency-injection/infrastructure/Container";
import { ViewStatus } from "@/context/shared/view-state/domain/ViewState";
import { problemOf } from "@/context/shared/error/infrastructure/problemOf";
import { isOutcomeUnknown } from "@/context/shared/http-client/domain/isOutcomeUnknown";
import type { ProblemDetails } from "@/context/shared/error/domain/ProblemDetails";
import type { SessionSummary } from "../domain/SessionSummary";
import type { SessionsRepository } from "../domain/SessionsRepository";

const SESSIONS_REPOSITORY_KEY = "SessionsRepository";

export interface MySessionsState {
  state: ViewStatus;
  sessions: SessionSummary[];
  problem: ProblemDetails | null;
  /** True when at least one session other than the current one can be revoked. */
  hasOtherSessions: boolean;
  revoking: boolean;
  revokeProblem: ProblemDetails | null;
  /** Resolves to whether they are known to be signed out; anything else is published as `revokeProblem`. */
  revokeOthers: () => Promise<boolean>;
  dismissRevokeProblem: () => void;
  reload: () => void;
}

/**
 * Loads the signed-in user's active sessions and exposes a "sign out other
 * devices" action that revokes every session but the current one, then refreshes
 * the list. Load and revoke failures are surfaced as RFC 9457 problems for the
 * UI to render; a revoke never touches the current session. When nobody can say
 * whether the revoke was carried out, the list is read again too: it is what tells.
 */
export function useMySessions(): MySessionsState {
  const repository = (): SessionsRepository =>
    container.get<SessionsRepository>(SESSIONS_REPOSITORY_KEY);

  const [state, setState] = useState<ViewStatus>(ViewStatus.LOADING);
  const [sessions, setSessions] = useState<SessionSummary[]>([]);
  const [problem, setProblem] = useState<ProblemDetails | null>(null);
  const [revoking, setRevoking] = useState(false);
  const [revokeProblem, setRevokeProblem] = useState<ProblemDetails | null>(null);

  const mountedRef = useRef(true);
  useEffect(() => {
    mountedRef.current = true;
    return () => {
      mountedRef.current = false;
    };
  }, []);

  const seqRef = useRef(0);

  const load = useCallback(async () => {
    const seq = ++seqRef.current;
    // A list already on screen stays there until the newer one arrives.
    setState((current) => (current === ViewStatus.READY ? current : ViewStatus.LOADING));
    setProblem(null);
    try {
      const result = await repository().list();
      if (!mountedRef.current || seq !== seqRef.current) return;
      setSessions(result);
      setState(result.length === 0 ? ViewStatus.EMPTY : ViewStatus.READY);
    } catch (error) {
      if (!mountedRef.current || seq !== seqRef.current) return;
      setProblem(problemOf(error));
      setState(ViewStatus.ERROR);
    }
    // repository() reads a container singleton; it is stable across renders.
  }, []);

  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect
    load();
  }, [load]);

  // State reaches the button a render later than a second press can.
  const runningRef = useRef(false);

  const revokeOthers = useCallback(async (): Promise<boolean> => {
    if (runningRef.current) return false;
    runningRef.current = true;
    setRevoking(true);
    setRevokeProblem(null);
    try {
      await repository().revokeOthers();
      if (mountedRef.current) await load();
      return true;
    } catch (error) {
      if (!mountedRef.current) return false;
      const failure = problemOf(error);
      // Told once the list has answered: until then the one on screen is from before the request.
      if (isOutcomeUnknown(failure)) await load();
      if (mountedRef.current) setRevokeProblem(failure);
      return false;
    } finally {
      runningRef.current = false;
      if (mountedRef.current) setRevoking(false);
    }
  }, [load]);

  const dismissRevokeProblem = useCallback(() => setRevokeProblem(null), []);
  const reload = useCallback(() => {
    load();
  }, [load]);

  const hasOtherSessions = sessions.some((session) => !session.current);

  return {
    state,
    sessions,
    problem,
    hasOtherSessions,
    revoking,
    revokeProblem,
    revokeOthers,
    dismissRevokeProblem,
    reload,
  };
}
