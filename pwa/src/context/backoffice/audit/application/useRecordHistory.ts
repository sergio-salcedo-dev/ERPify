"use client";

import { isDeadCursor } from "@/context/shared/search/application/isDeadCursor";
import { useCallback, useEffect, useRef, useState } from "react";
import { container } from "@/context/shared/dependency-injection/infrastructure/Container";
import { HttpError } from "@/context/shared/http-client/domain/HttpError";
import { ViewStatus } from "@/context/shared/view-state/domain/ViewState";
import { problemOf } from "@/context/shared/error/infrastructure/problemOf";
import type { ProblemDetails } from "@/context/shared/error/domain/ProblemDetails";
import type { AuditEntry } from "../domain/AuditEntry";
import type { AuditedRecord } from "../domain/AuditedRecord";
import type {
  AuditTimelineNavigator,
  AuditTimelinePage,
  AuditTimelineRepository,
} from "../domain/AuditTimelineRepository";
import { recordHistoryCriteria } from "./recordHistory";

/** DI binding identifiers — kept in lock-step with the audit bindings in `Container.ts`. */
const REPOSITORY_KEY = "BackOfficeAuditTimelineRepository";
const NAVIGATOR_KEY = "BackOfficeAuditTimelineNavigator";

export interface RecordHistoryState {
  /** LOADING, READY, EMPTY or ERROR — the state of the FIRST page; later pages never replace it. */
  status: ViewStatus;
  entries: AuditEntry[];
  /** Why the first page failed. */
  problem: ProblemDetails | null;
  hasMore: boolean;
  loadingMore: boolean;
  /** Why the last "load more" failed while it can still be asked again; the entries shown stay. */
  moreProblem: ProblemDetails | null;
  /** Earlier entries exist and cannot be reached from here: the page gave no usable way on. */
  truncated: boolean;
  /** The record was written after the entries shown were read. Nothing is re-read until asked. */
  stale: boolean;
  /** Starts reading the next page; false when there is none or a read is already in flight. */
  loadMore: () => boolean;
  reload: () => void;
}

interface Continuation {
  nextLink: string | null;
  truncated: boolean;
}

/** A page that says more exists and names no way to it is malformed, never the end of the list. */
function continuationOf(page: AuditTimelinePage): Continuation {
  if (!page.hasNext) return { nextLink: null, truncated: false };
  const nextLink = page.links.next;
  return nextLink === null ? { nextLink: null, truncated: true } : { nextLink, truncated: false };
}

const NO_CONTINUATION: Continuation = { nextLink: null, truncated: false };

/**
 * One record's change history as an accumulating list: the first page is a criteria search, every
 * further one follows the server's `next` link verbatim and is APPENDED, so a reader scrolls one
 * growing list instead of paging a window. A failed continuation keeps what is already on screen and
 * reports apart from a failed first page. Each load carries a token, and a response whose token is
 * stale — the record changed identity, or a reload superseded it — is dropped.
 *
 * Every read is recorded by the API, so the hook reads when it mounts, when the record becomes a
 * different one, and when asked (`loadMore`, `reload`) — never because `revision` moved. A new
 * `revision` for the same record only raises `stale`.
 */
export function useRecordHistory(record: AuditedRecord, revision?: string): RecordHistoryState {
  const { resourceType, resourceId } = record;
  const [status, setStatus] = useState<ViewStatus>(ViewStatus.LOADING);
  const [entries, setEntries] = useState<AuditEntry[]>([]);
  const [problem, setProblem] = useState<ProblemDetails | null>(null);
  const [continuation, setContinuation] = useState<Continuation>(NO_CONTINUATION);
  const [loadingMore, setLoadingMore] = useState(false);
  const [moreProblem, setMoreProblem] = useState<ProblemDetails | null>(null);
  const [readRevision, setReadRevision] = useState(revision);
  const seqRef = useRef(0);
  const busyRef = useRef(false);
  const revisionRef = useRef(revision);
  useEffect(() => {
    revisionRef.current = revision;
  }, [revision]);

  const loadFirstPage = useCallback(async () => {
    const seq = ++seqRef.current;
    busyRef.current = true;
    setStatus(ViewStatus.LOADING);
    setEntries([]);
    setContinuation(NO_CONTINUATION);
    setProblem(null);
    setMoreProblem(null);
    setLoadingMore(false);
    setReadRevision(revisionRef.current);
    try {
      const page = await container
        .get<AuditTimelineRepository>(REPOSITORY_KEY)
        .search(recordHistoryCriteria({ resourceType, resourceId }));
      if (seq !== seqRef.current) return;
      setEntries(page.entries);
      setContinuation(continuationOf(page));
      setStatus(page.entries.length === 0 ? ViewStatus.EMPTY : ViewStatus.READY);
    } catch (error) {
      if (seq !== seqRef.current) return;
      setProblem(problemOf(error));
      setStatus(ViewStatus.ERROR);
    } finally {
      if (seq === seqRef.current) busyRef.current = false;
    }
  }, [resourceType, resourceId]);

  const { nextLink } = continuation;

  const followNext = useCallback(
    async (link: string) => {
      const seq = ++seqRef.current;
      busyRef.current = true;
      setLoadingMore(true);
      setMoreProblem(null);
      try {
        const page = await container.get<AuditTimelineNavigator>(NAVIGATOR_KEY).follow(link);
        if (seq !== seqRef.current) return;
        setEntries((shown) => [...shown, ...page.entries]);
        setContinuation(continuationOf(page));
      } catch (error) {
        if (seq !== seqRef.current) return;
        if (isDeadCursor(error)) {
          // The link is dead for good and the history is still there: read it again from its first page,
          // which carries no cursor and so cannot be refused the same way.
          loadFirstPage();
          return;
        }
        if (error instanceof HttpError) {
          setMoreProblem(error.problem);
        } else {
          // The link itself was refused before any request: asking again would refuse it again.
          setContinuation({ nextLink: null, truncated: true });
        }
      } finally {
        if (seq === seqRef.current) {
          busyRef.current = false;
          setLoadingMore(false);
        }
      }
    },
    [loadFirstPage],
  );

  const loadMore = useCallback((): boolean => {
    if (busyRef.current || nextLink === null) return false;
    followNext(nextLink);
    return true;
  }, [nextLink, followNext]);

  const reload = useCallback(() => {
    if (busyRef.current) return;
    loadFirstPage();
  }, [loadFirstPage]);

  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect
    loadFirstPage();
    return () => {
      // Whatever is in flight answers a record no longer shown.
      seqRef.current += 1;
      busyRef.current = false;
    };
  }, [loadFirstPage]);

  return {
    status,
    entries,
    problem,
    hasMore: nextLink !== null,
    loadingMore,
    moreProblem,
    truncated: continuation.truncated,
    stale: status !== ViewStatus.LOADING && revision !== readRevision,
    loadMore,
    reload,
  };
}
