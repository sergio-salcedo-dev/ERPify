"use client";

import { useCallback, useEffect, useRef, useState } from "react";
import { container } from "@/context/shared/dependency-injection/infrastructure/Container";
import { ViewStatus } from "@/context/shared/view-state/domain/ViewState";
import type { ProblemDetails } from "@/context/shared/error/domain/ProblemDetails";
import type { AuditEntry } from "../domain/AuditEntry";
import type {
  AuditTimelineNavigator,
  AuditTimelinePage,
  AuditTimelineRepository,
} from "../domain/AuditTimelineRepository";
import { problemOf } from "./problemOf";
import { recordHistoryCriteria, type AuditedRecord } from "./recordHistory";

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
  /** Why the last "load more" failed; the entries already shown stay. */
  moreProblem: ProblemDetails | null;
  loadMore: () => void;
  reload: () => void;
}

function nextLinkOf(page: AuditTimelinePage): string | null {
  return page.hasNext ? page.links.next : null;
}

/**
 * One record's change history as an accumulating list: the first page is a criteria search, every
 * further one follows the server's `next` link verbatim and is APPENDED, so a reader scrolls one
 * growing list instead of paging a window. A failed continuation keeps what is already on screen and
 * reports apart from a failed first page. Each load carries a token, and a response whose token is
 * stale — the record changed, or a reload superseded it — is dropped.
 */
export function useRecordHistory(record: AuditedRecord): RecordHistoryState {
  const { resourceType, resourceId } = record;
  const [status, setStatus] = useState<ViewStatus>(ViewStatus.LOADING);
  const [entries, setEntries] = useState<AuditEntry[]>([]);
  const [problem, setProblem] = useState<ProblemDetails | null>(null);
  const [nextLink, setNextLink] = useState<string | null>(null);
  const [loadingMore, setLoadingMore] = useState(false);
  const [moreProblem, setMoreProblem] = useState<ProblemDetails | null>(null);
  const seqRef = useRef(0);
  const busyRef = useRef(false);

  const loadFirstPage = useCallback(async () => {
    const seq = ++seqRef.current;
    busyRef.current = true;
    setStatus(ViewStatus.LOADING);
    setProblem(null);
    setMoreProblem(null);
    setLoadingMore(false);
    try {
      const page = await container
        .get<AuditTimelineRepository>(REPOSITORY_KEY)
        .search(recordHistoryCriteria({ resourceType, resourceId }));
      if (seq !== seqRef.current) return;
      setEntries(page.entries);
      setNextLink(nextLinkOf(page));
      setStatus(page.entries.length === 0 ? ViewStatus.EMPTY : ViewStatus.READY);
    } catch (error) {
      if (seq !== seqRef.current) return;
      setEntries([]);
      setNextLink(null);
      setProblem(problemOf(error));
      setStatus(ViewStatus.ERROR);
    } finally {
      if (seq === seqRef.current) busyRef.current = false;
    }
  }, [resourceType, resourceId]);

  const loadMore = useCallback(async () => {
    if (busyRef.current || nextLink === null) return;
    const seq = ++seqRef.current;
    busyRef.current = true;
    setLoadingMore(true);
    setMoreProblem(null);
    try {
      const page = await container.get<AuditTimelineNavigator>(NAVIGATOR_KEY).follow(nextLink);
      if (seq !== seqRef.current) return;
      setEntries((shown) => [...shown, ...page.entries]);
      setNextLink(nextLinkOf(page));
    } catch (error) {
      if (seq !== seqRef.current) return;
      setMoreProblem(problemOf(error));
    } finally {
      if (seq === seqRef.current) {
        busyRef.current = false;
        setLoadingMore(false);
      }
    }
  }, [nextLink]);

  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect
    loadFirstPage();
    return () => {
      // Whatever is in flight answers a record no longer shown.
      seqRef.current += 1;
    };
  }, [loadFirstPage]);

  return {
    status,
    entries,
    problem,
    hasMore: nextLink !== null,
    loadingMore,
    moreProblem,
    loadMore,
    reload: loadFirstPage,
  };
}
