"use client";

import { useCallback, useEffect, useRef, useState } from "react";
import { container } from "@/context/shared/dependency-injection/infrastructure/Container";
import { HttpError } from "@/context/shared/http-client/domain/HttpError";
import type { ProblemDetails } from "@/context/shared/error/domain/ProblemDetails";
import { ViewStatus } from "@/context/shared/view-state/domain/ViewState";
import { HttpStatus } from "@/context/shared/http-client/domain/HttpStatus";
import type { CrudRepository } from "../domain/CrudRepository";

/** The answers that leave nothing of the item to show: it is gone, or it is no longer this reader's to see. */
const WITHDRAWN: ReadonlySet<number | undefined> = new Set([
  HttpStatus.FORBIDDEN,
  HttpStatus.NOT_FOUND,
]);

/**
 * Single-item fetch lifecycle for detail/edit pages.
 *
 * Reading again an item already on screen leaves it there, with whatever was typed beside it. If that read fails the
 * item stays and `isStale` says so, with the `problem`, until one succeeds; an answer that withdraws the item takes it
 * off the screen. `isReading` covers every read, the silent ones too.
 */
export function useResourceItem<T, TInput>(repositoryKey: string, id: string) {
  const [item, setItem] = useState<T | null>(null);
  const [state, setState] = useState<ViewStatus>(ViewStatus.LOADING);
  const [problem, setProblem] = useState<ProblemDetails | null>(null);
  const [isStale, setIsStale] = useState(false);
  const [isReading, setIsReading] = useState(true);
  const shownIdRef = useRef<string | null>(null);
  const mounted = useRef(true);
  useEffect(() => {
    mounted.current = true;
    return () => {
      mounted.current = false;
    };
  }, []);

  // Monotonic request token: when `id` changes, a slower earlier fetch must not
  // overwrite the result of the newer one (out-of-order resolution would show
  // the wrong item).
  const seqRef = useRef(0);

  const load = useCallback(async () => {
    const seq = ++seqRef.current;
    const isShown = shownIdRef.current === id;
    setIsReading(true);
    if (!isShown) {
      shownIdRef.current = null;
      setState(ViewStatus.LOADING);
      setProblem(null);
      setIsStale(false);
    }
    try {
      const result = await container.get<CrudRepository<T, TInput>>(repositoryKey).find(id);
      if (!mounted.current || seq !== seqRef.current) return;
      shownIdRef.current = id;
      setItem(result);
      setState(ViewStatus.READY);
      setProblem(null);
      setIsStale(false);
      setIsReading(false);
    } catch (err) {
      if (!mounted.current || seq !== seqRef.current) return;
      const failed = err instanceof HttpError ? err.problem : null;
      setProblem(failed);
      setIsReading(false);
      if (isShown && !WITHDRAWN.has(failed?.status)) {
        setIsStale(true);
        return;
      }
      shownIdRef.current = null;
      setItem(null);
      setIsStale(false);
      setState(ViewStatus.ERROR);
    }
  }, [repositoryKey, id]);

  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect
    load();
  }, [load]);

  return { item, state, problem, isStale, isReading, reload: load };
}
