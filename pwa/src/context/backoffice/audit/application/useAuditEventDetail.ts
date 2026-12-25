"use client";

import { useCallback, useEffect, useRef, useState } from "react";
import { container } from "@/context/shared/dependency-injection/infrastructure/Container";
import { telemetry } from "@/context/shared/observability/infrastructure";
import { apiScope } from "@/context/shared/observability/domain/TelemetryScope";
import { problemOf } from "@/context/shared/error/infrastructure/problemOf";
import { HttpError } from "@/context/shared/http-client/domain/HttpError";
import type { ProblemDetails } from "@/context/shared/error/domain/ProblemDetails";
import type { AuditEventDetail } from "../domain/AuditChange";
import type { AuditEventDetailRepository } from "../domain/AuditEventDetailRepository";

/** DI binding identifier — kept in lock-step with the audit bindings in `Container.ts`. */
const REPOSITORY_KEY = "BackOfficeAuditEventDetailRepository";

export interface AuditEventDetailState {
  detail: AuditEventDetail | null;
  loading: boolean;
  /** Why the read of the current id failed; null while it is pending, done, or there is no id. */
  problem: ProblemDetails | null;
  /** Reads the current id again. Each read is recorded by the API, so it runs only when asked. */
  retry: () => void;
}

/**
 * Lean, read-only fetch of one audit event's detail (the diff) when a timeline row opens. Deliberately
 * a sibling of `useAuditTimeline`, not part of it: the detail is a separate resource, lifted on demand
 * so the keyset list stays slim. A monotonic request guard discards a slow response superseded by a
 * newer open; a failed read leaves `detail` null and reports its `problem`, so a consumer can tell it
 * from a read still pending — the diff is a secondary read and never blocks the slim row already on
 * screen.
 */
export function useAuditEventDetail(id: string | null): AuditEventDetailState {
  const [detail, setDetail] = useState<AuditEventDetail | null>(null);
  const [loading, setLoading] = useState(false);
  const [problem, setProblem] = useState<ProblemDetails | null>(null);

  const mountedRef = useRef(true);
  useEffect(() => {
    mountedRef.current = true;
    return () => {
      mountedRef.current = false;
    };
  }, []);

  const seqRef = useRef(0);

  const load = useCallback(async (entryId: string | null) => {
    const seq = ++seqRef.current;
    setProblem(null);
    if (entryId === null) {
      setDetail(null);
      setLoading(false);
      return;
    }
    setLoading(true);
    setDetail(null);
    // Fire-and-forget read: the awaited work lives in this block-bodied async function, never the
    // effect's return slot, so React treats the effect as synchronous and never awaits the promise.
    try {
      const repository = container.get<AuditEventDetailRepository>(REPOSITORY_KEY);
      const result = await repository.findById(entryId);
      if (!mountedRef.current || seq !== seqRef.current) return;
      setDetail(result);
    } catch (error) {
      if (!mountedRef.current || seq !== seqRef.current) return;
      if (error instanceof HttpError) {
        telemetry.error("failed to load audit event detail", {
          scope: apiScope("audit-event-detail"),
          cause: error,
        });
      }
      setDetail(null);
      setProblem(problemOf(error));
    } finally {
      if (mountedRef.current && seq === seqRef.current) setLoading(false);
    }
  }, []);

  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect
    load(id);
  }, [id, load]);

  const retry = useCallback(() => {
    load(id);
  }, [id, load]);

  return { detail, loading, problem, retry };
}
