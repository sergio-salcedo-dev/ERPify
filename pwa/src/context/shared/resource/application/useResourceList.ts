"use client";

import { useCallback, useEffect, useMemo, useRef, useState } from "react";
import { container } from "@/context/shared/dependency-injection/infrastructure/Container";
import { HttpError } from "@/context/shared/http-client/domain/HttpError";
import { isOutcomeUnknown } from "@/context/shared/http-client/domain/isOutcomeUnknown";
import { isDeadCursor } from "@/context/shared/search/application/isDeadCursor";
import { HttpStatus } from "@/context/shared/http-client/domain/HttpStatus";
import { ViewStatus } from "@/context/shared/view-state/domain/ViewState";
import { useFocusFallback } from "@/context/shared/keyboard/application/useFocusFallback";
import { KeyboardKey } from "@/context/shared/keyboard/domain/KeyboardKey";
import { toastNotifier } from "@/context/shared/notification/infrastructure/Toast";
import type { ProblemDetails } from "@/context/shared/error/domain/ProblemDetails";
import { problemOf } from "@/context/shared/error/infrastructure/problemOf";
import type { PageEnvelope } from "@/context/shared/search/domain";
import type {
  CrudRepository,
  ResourceSearchCriteria,
  ResourceSearchPage,
} from "../domain/CrudRepository";
import type { ResourceSearchNavigator } from "../domain/ResourceSearchNavigator";
import type { QueryState } from "./createQueryState";
import type { ResourceListCopy } from "./ResourceListCopy";

/** The selection narrowed to the listed rows; the same set when nothing dropped out, so React skips the render. */
function keepListed(selected: Set<string>, items: readonly { id: string }[]): Set<string> {
  if (selected.size === 0) return selected;

  const listed = new Set(items.map((item) => item.id));
  const kept = new Set([...selected].filter((id) => listed.has(id)));

  return kept.size === selected.size ? selected : kept;
}

/**
 * Persistent delete-error state for the list (one error per mutation origin): a
 * new attempt's failure replaces it, a success clears it, a dismiss closes it.
 * `itemId` is the row whose delete failed (drives neighbor focus after a
 * stale-404 refresh); `scope` decides where focus lands after recovery.
 */
export interface DeleteErrorState {
  problem: ProblemDetails;
  itemId: string;
  scope: "single" | "bulk";
}

export interface UseResourceListConfig<T extends { id: string }, F> {
  repositoryKey: string;
  navigatorKey: string;
  query: QueryState<F>;
  toCriteria: (filter: F, sort: QueryState<F>["sort"], limit: number) => ResourceSearchCriteria;
  hasActiveFilter: (filter: F) => boolean;
  /** Human label for an item, used in delete toasts. */
  getLabel: (item: T) => string;
  /** Row testids to focus after an optimistic delete (visible one wins). */
  rowFocusTestIds?: (id: string) => string[];
  /** Testid of the bulk-bar delete control, focused after a bulk-error refresh. */
  bulkDeleteTestId?: string;
  /** What the list says about its own actions, written by the page. */
  copy: ResourceListCopy;
}

function isNotFoundError(reason: unknown): boolean {
  return reason instanceof HttpError && reason.problem.status === HttpStatus.NOT_FOUND;
}

/**
 * Generalized list state machine for a cursor-only, server-driven list. Drives
 * two load paths (criteria search vs verbatim link follow), a monotonic request
 * guard, query-reset-on-change, derived boundary state, page selection,
 * optimistic single + bulk delete (with existence re-probe), record peek,
 * empty-page recovery, and focus/announcement management. There is no realtime
 * channel of its own; callers that drive their own reconciliation use
 * `silentReload` (manual background refresh) and `markDeleted` (tombstone an
 * out-of-band deletion so the bulk restore won't resurrect it).
 */
export function useResourceList<T extends { id: string }, F, TInput>(
  config: UseResourceListConfig<T, F>,
) {
  const { query } = config;
  // Read when a sentence is said, never stored: a toast or an announcement is in the language the page has
  // at that moment.
  const { copy } = config;
  const repository = (): CrudRepository<T, TInput> =>
    container.get<CrudRepository<T, TInput>>(config.repositoryKey);
  const navigator = (): ResourceSearchNavigator<T> =>
    container.get<ResourceSearchNavigator<T>>(config.navigatorKey);

  const [state, setState] = useState<ViewStatus>(ViewStatus.LOADING);
  const [items, setItems] = useState<T[]>([]);
  const [pagination, setPagination] = useState<PageEnvelope | null>(null);
  const [problem, setProblem] = useState<ProblemDetails | null>(null);
  const [selectedIds, setSelectedIds] = useState<Set<string>>(() => new Set());
  const [deleteError, setDeleteError] = useState<DeleteErrorState | null>(null);

  const mountedRef = useRef(true);
  useEffect(() => {
    mountedRef.current = true;
    return () => {
      mountedRef.current = false;
    };
  }, []);

  const listContainerRef = useRef<HTMLDivElement>(null);
  // A control that asks for other rows (a page step, the page size, a column header, a retry) leaves the screen
  // with the current ones; one that stays, in the toolbar or outside the list, keeps the focus.
  const focusFallback = useFocusFallback(listContainerRef, state === ViewStatus.LOADING);
  const reloadingRef = useRef(false);
  // True only while a load that replaces the rows with a skeleton runs. A silent refresh leaves the page and its
  // prev/next controls on screen, so it must not make them deaf.
  const loadingVisiblyRef = useRef(false);
  // The server-issued link that produced the current view, or null for the
  // first page (a plain query). State, not a ref: navigation re-runs the load
  // effect by changing it, and the query-change reset clears it during render.
  // The link is an opaque transport token forwarded verbatim, never parsed.
  const [activeLink, setActiveLink] = useState<string | null>(null);
  // Monotonic request token: a slow in-flight response whose token is no longer
  // current is discarded, so a debounced filter + a page click never let an
  // older result overwrite a newer one.
  const seqRef = useRef(0);
  // Ids this client has seen deleted since the last successful load — consulted
  // by the bulk restore so a row deleted mid-flight stays gone. Pruned on every
  // successful load except while a bulk delete is in flight.
  const deletedIdsRef = useRef<Set<string>>(new Set());
  const bulkDeleteInFlightRef = useRef(false);
  // Recovery links already followed since the last non-empty load — guards the
  // empty-page recovery against re-issuing the same follow() if the server keeps
  // returning an empty tail page (the in-memory mock clamps the cursor, a real
  // API may not). Cleared whenever a load yields rows.
  const recoveryLinksRef = useRef<Set<string>>(new Set());
  // A `defer` reconcile asked for while a load was already running, drained once that load settles. Only the
  // current load drains it: a query change retires the in-flight read, and its closure would re-issue the
  // query the user has just left.
  const pendingSilentReloadRef = useRef(false);

  const { filter, sort, pageSize } = query;

  const showPage = useCallback((page: ResourceSearchPage<T>): void => {
    if (!bulkDeleteInFlightRef.current) {
      deletedIdsRef.current = new Set();
    }
    if (page.items.length > 0) recoveryLinksRef.current.clear();
    setItems(page.items);
    setPagination({
      hasNext: page.hasNext,
      hasPrev: page.hasPrev,
      count: page.count,
      links: page.links,
    });
    // Selection is scoped to the visible page: ids absent from the new
    // page drop out, so the bulk count never counts rows the user cannot see.
    setSelectedIds((prev) => keepListed(prev, page.items));
  }, []);

  const loadItems = useCallback(
    async (options?: { silent?: boolean }) => {
      const seq = ++seqRef.current;
      if (!options?.silent) {
        focusFallback.hold();
        setState(ViewStatus.LOADING);
        setProblem(null);
      }
      reloadingRef.current = true;
      loadingVisiblyRef.current = !options?.silent;
      try {
        const criteria = config.toCriteria(filter, sort, pageSize);
        // Two load paths: a fresh criteria search (first page of a query) or a
        // verbatim follow of a server-issued link. The link is opaque and
        // self-contained, so the navigator needs nothing but the link itself.
        const result =
          activeLink === null
            ? await repository().search(criteria)
            : await navigator().follow(activeLink);
        if (!mountedRef.current || seq !== seqRef.current) return;
        showPage(result);
        setState(ViewStatus.READY);
      } catch (err) {
        if (!mountedRef.current || seq !== seqRef.current) return;
        // A dead cursor is not an error of the list: drop it and let the load effect read the first page
        // of the same query. Only a followed link restarts, so a request that carried no cursor cannot loop.
        if (activeLink !== null && isDeadCursor(err)) {
          setActiveLink(null);
          return;
        }
        if (options?.silent) return;
        setProblem(problemOf(err));
        setState(ViewStatus.ERROR);
      } finally {
        // The flag is cleared whichever load settles, because a retired one still owns it: leaving it set
        // would let a reconcile asked for against the abandoned query drain into the next one, issuing a
        // silent read nobody requested. Only the current load re-issues — a retired closure would re-run the
        // query the user has just left.
        const pendingSilentReload = pendingSilentReloadRef.current;
        pendingSilentReloadRef.current = false;

        if (seq === seqRef.current) {
          reloadingRef.current = false;
          loadingVisiblyRef.current = false;
          // One at most, and only after this load settled, so a burst of triggers collapses into a single
          // follow-up read instead of a queue of them.
          if (pendingSilentReload) {
            loadItems({ silent: true });
          }
        }
      }
    },
    // eslint-disable-next-line react-hooks/exhaustive-deps
    [filter, sort, pageSize, activeLink],
  );

  const navigateTo = useCallback((link: string) => {
    setActiveLink(link);
  }, []);

  // Cursor navigation lives here, not at each call site: resolving the prev/next
  // envelope link and following it is derived knowledge the hook already owns
  // (it holds `pagination` and `navigateTo`). Consumers get ready affordances;
  // the per-entity pagination components stay pure representation.
  //
  // The in-flight guard mirrors the recovery effect: until a load resolves and
  // replaces the envelope, `pagination` still holds the current page's links, so
  // a second click would re-follow the same cursor (skipping/repeating a page) or
  // race the empty-page recovery navigation. Ignoring clicks while loading keeps
  // one step per settled page. A silent refresh is not a reason to ignore one: the
  // navigation takes a newer request token, so the refresh is discarded when it lands.
  // Gate the affordance on the link being present, not just the flag: a control
  // is enabled only when there is a cursor to follow. If the envelope ever
  // reports `hasNext` while `links.next` is null, the button would otherwise
  // render enabled yet no-op on click (the D-A11y contract disables on a null
  // link). The `&&` only ever tightens the flag — never enables what it denied.
  const hasPrev = (pagination?.hasPrev ?? false) && pagination?.links.prev != null;
  const hasNext = (pagination?.hasNext ?? false) && pagination?.links.next != null;
  const stepTo = useCallback(
    (link: string | null | undefined) => {
      if (loadingVisiblyRef.current || !link) return;
      navigateTo(link);
    },
    [navigateTo],
  );
  const goPrev = useCallback(() => stepTo(pagination?.links.prev), [pagination, stepTo]);
  const goNext = useCallback(() => stepTo(pagination?.links.next), [pagination, stepTo]);

  const reload = (): Promise<void> => loadItems();

  // Recover from an emptied page beyond the first: follow a remaining step so
  // the user lands on real rows instead of the filtered-to-zero panel.
  useEffect(() => {
    if (state !== ViewStatus.READY || items.length > 0 || reloadingRef.current) return;
    const recoveryLink = pagination?.links.prev ?? pagination?.links.next;
    if (!recoveryLink || recoveryLinksRef.current.has(recoveryLink)) return;
    recoveryLinksRef.current.add(recoveryLink);

    navigateTo(recoveryLink);
  }, [state, items.length, pagination, navigateTo]);

  useEffect(() => {
    loadItems();
  }, [loadItems]);

  // Derived boundary state: an empty page with no active filter and no nav
  // affordance reads as first-run empty; otherwise it stays READY.
  const boundaryState = useMemo<ViewStatus>(() => {
    if (state === ViewStatus.LOADING || state === ViewStatus.ERROR) return state;
    const hasNavAffordance = (pagination?.hasPrev ?? false) || (pagination?.hasNext ?? false);
    return items.length === 0 && !config.hasActiveFilter(filter) && !hasNavAffordance
      ? ViewStatus.EMPTY
      : ViewStatus.READY;
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [state, items.length, filter, pagination]);

  // Reset to the first page when the query changes, adjusting state during
  // render — dropping the active link discards the stale cursor before the next
  // request. loadItems then re-runs (its identity changes with these deps).
  const [prevFilter, setPrevFilter] = useState(filter);
  const [prevSort, setPrevSort] = useState(sort);
  const [prevPageSize, setPrevPageSize] = useState(pageSize);
  if (filter !== prevFilter || sort !== prevSort || pageSize !== prevPageSize) {
    setPrevFilter(filter);
    setPrevSort(sort);
    setPrevPageSize(pageSize);
    setActiveLink(null);
  }

  // After an optimistic delete removes the active row, focus moves to the
  // neighbor instead of falling back to <body>.
  const pendingFocusIdRef = useRef<string | null>(null);
  const pendingBulkFocusRef = useRef(false);
  const [refreshed, setRefreshed] = useState(false);

  const deleteItem = (id: string): void => {
    deletedIdsRef.current.add(id);
    const deleted = items.find((item) => item.id === id);
    toastNotifier.success(
      copy.deleted(),
      deleted ? { description: config.getLabel(deleted) } : undefined,
    );
    setDeleteError(null);
    const index = items.findIndex((item) => item.id === id);
    const neighbor = index === -1 ? undefined : (items[index + 1] ?? items[index - 1]);
    pendingFocusIdRef.current = neighbor && neighbor.id !== id ? neighbor.id : null;
    setItems((prev) => prev.filter((item) => item.id !== id));
    setSelectedIds((prev) => {
      if (!prev.has(id)) return prev;
      const next = new Set(prev);
      next.delete(id);
      return next;
    });
  };

  const deleteFailed = useCallback((id: string, failure: ProblemDetails): void => {
    setDeleteError({ problem: failure, itemId: id, scope: "single" });
  }, []);

  const handleDeleteErrorRefresh = async (): Promise<void> => {
    const current = deleteError;
    if (!current) return;
    if (current.scope === "single") {
      const index = items.findIndex((item) => item.id === current.itemId);
      const neighbor = index === -1 ? undefined : (items[index + 1] ?? items[index - 1]);
      pendingFocusIdRef.current = neighbor && neighbor.id !== current.itemId ? neighbor.id : null;
    } else {
      pendingBulkFocusRef.current = true;
    }
    setDeleteError(null);
    setRefreshed(false);
    await loadItems();
    if (current.scope === "single") {
      setRefreshed(true);
    }
  };

  useEffect(() => {
    const id = pendingFocusIdRef.current;
    if (!id) return;
    pendingFocusIdRef.current = null;
    const selectors = config.rowFocusTestIds?.(globalThis.CSS.escape(id)) ?? [];
    const rows =
      selectors.length > 0
        ? globalThis.document.querySelectorAll<HTMLElement>(
            selectors.map((testId) => `[data-testid="${testId}"]`).join(", "),
          )
        : globalThis.document.querySelectorAll<HTMLElement>("[data-no-focus-target]");
    const row = [...rows].find((el) => el.offsetParent !== null) ?? rows[0];
    if (row) {
      row.focus();
    } else {
      listContainerRef.current?.focus();
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [items]);

  const toggleSelect = useCallback((id: string): void => {
    setSelectedIds((prev) => {
      const next = new Set(prev);
      if (next.has(id)) {
        next.delete(id);
      } else {
        next.add(id);
      }
      return next;
    });
  }, []);

  const clearSelection = useCallback((): void => setSelectedIds(new Set()), []);

  // Tombstone an id deleted out-of-band (e.g. a realtime `deleted` event): record
  // it so the bulk restore won't resurrect a row deleted mid-flight, and drop it
  // from the selection. It does not refetch — callers pair it with `silentReload`.
  const markDeleted = useCallback((id: string): void => {
    deletedIdsRef.current.add(id);
    setSelectedIds((prev) => {
      if (!prev.has(id)) return prev;
      const next = new Set(prev);
      next.delete(id);
      return next;
    });
  }, []);

  // Esc clears the selection when no transient layer is open.
  useEffect(() => {
    const el = listContainerRef.current;
    if (!el) return;
    const handleKeyDown = (event: globalThis.KeyboardEvent): void => {
      if (event.key !== KeyboardKey.ESCAPE || event.defaultPrevented) return;
      setSelectedIds((prev) => (prev.size > 0 ? new Set<string>() : prev));
    };
    el.addEventListener("keydown", handleKeyDown);
    return () => el.removeEventListener("keydown", handleKeyDown);
  }, []);

  useEffect(() => {
    if (!pendingBulkFocusRef.current) return;
    if (state === ViewStatus.ERROR) {
      pendingBulkFocusRef.current = false;
      return;
    }
    if (state !== ViewStatus.READY) return;
    pendingBulkFocusRef.current = false;
    if (selectedIds.size > 0 && config.bulkDeleteTestId) {
      globalThis.document
        .querySelector<HTMLElement>(`[data-testid="${config.bulkDeleteTestId}"]`)
        ?.focus();
    } else {
      listContainerRef.current?.focus();
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [state, selectedIds, items]);

  // Selection announcements: the polite region is always mounted and rapid
  // changes coalesce into the final count.
  const [announcedCount, setAnnouncedCount] = useState<number | null>(null);
  const prevSelectionCountRef = useRef(0);
  useEffect(() => {
    const count = selectedIds.size;
    const previous = prevSelectionCountRef.current;
    prevSelectionCountRef.current = count;
    if (count === previous) return;
    const timer = setTimeout(() => {
      setAnnouncedCount(count);
    }, 400);
    return () => clearTimeout(timer);
  }, [selectedIds]);
  const selectionAnnouncement = ((): string => {
    if (announcedCount === null) return "";
    return announcedCount === 0 ? copy.selectionCleared() : copy.selected(announcedCount);
  })();

  // Record peek: a peeked row deleted meanwhile already unmounts the drawer
  // (it derives from `items`); clearing the id keeps it from reopening.
  const [peekId, setPeekId] = useState<string | null>(null);
  useEffect(() => {
    if (peekId === null || items.some((item) => item.id === peekId)) return;
    // eslint-disable-next-line react-hooks/set-state-in-effect
    setPeekId(null);
    listContainerRef.current?.focus();
  }, [items, peekId]);

  const handleBulkDelete = async (): Promise<void> => {
    if (bulkDeleteInFlightRef.current) return;
    const ids = [...selectedIds].filter((id) => items.some((item) => item.id === id));
    if (ids.length === 0) return;
    bulkDeleteInFlightRef.current = true;
    try {
      await runBulkDelete(ids);
    } finally {
      bulkDeleteInFlightRef.current = false;
    }
  };

  const runBulkDelete = async (ids: string[]): Promise<void> => {
    const repo = repository();
    const probes = await Promise.allSettled(ids.map((id) => repo.find(id)));
    if (!mountedRef.current) return;
    const staleIndex = probes.findIndex(
      (probe) => probe.status === "rejected" && isNotFoundError(probe.reason),
    );
    if (staleIndex !== -1) {
      const stale = probes[staleIndex] as PromiseRejectedResult;
      setDeleteError({
        problem: (stale.reason as HttpError).problem,
        itemId: ids[staleIndex],
        scope: "bulk",
      });
      toastNotifier.error(copy.bulkBlocked());
      return;
    }

    const snapshot = items;
    const removing = new Set(ids);
    setItems((prev) => prev.filter((item) => !removing.has(item.id)));
    setSelectedIds(new Set());

    const results = await Promise.allSettled(ids.map((id) => repo.delete(id)));
    if (!mountedRef.current) return;

    const rejections = ids.flatMap((id, index) => {
      const result = results[index];
      if (result.status === "fulfilled") deletedIdsRef.current.add(id);
      if (result.status === "fulfilled") return [];
      const reason = result.reason as unknown;
      return [{ id, reason, problem: problemOf(reason) }];
    });
    const succeeded = ids.length - rejections.length;
    if (succeeded > 0) {
      toastNotifier.success(copy.deletedMany(succeeded));
    }
    if (rejections.length === 0) {
      setDeleteError(null);
      return;
    }
    // A row nobody can say was deleted comes first: the count of failures would claim it is still there.
    const unknown = rejections.find((rejection) => isOutcomeUnknown(rejection.problem));
    const shown = unknown ?? rejections[0];
    setDeleteError({ problem: shown.problem, itemId: shown.id, scope: "bulk" });
    if (unknown) {
      toastNotifier.error(copy.bulkUnknown());
    } else {
      toastNotifier.error(copy.bulkPartial(), {
        description: copy.bulkPartialDetail(rejections.length, ids.length),
      });
    }

    const restorableIds = rejections
      .filter(({ reason }) => !isNotFoundError(reason))
      .map(({ id }) => id);
    if (restorableIds.length === 0) return;
    const reprobes = await Promise.allSettled(restorableIds.map((id) => repo.find(id)));
    if (!mountedRef.current) return;
    const confirmed = new Set(
      restorableIds.filter((_, index) => {
        const reprobe = reprobes[index];
        return reprobe.status === "fulfilled" || !isNotFoundError(reprobe.reason);
      }),
    );
    for (const id of deletedIdsRef.current) confirmed.delete(id);
    if (confirmed.size === 0) return;
    const restored = snapshot.filter((item) => confirmed.has(item.id));
    setItems((prev) => {
      const present = new Set(prev.map((item) => item.id));
      return [...prev, ...restored.filter((item) => !present.has(item.id))];
    });
    setSelectedIds((prev) => new Set([...prev, ...confirmed]));
  };

  /**
   * A silent reconcile, and what happens when one is already running is the caller's call, because the two
   * kinds of caller need opposite answers.
   *
   * `drop` (the default) is for a stream of notifications nobody is waiting on — realtime deltas. A burst
   * collapses into the one read already in flight; a delta the read was too early to carry heals on the next
   * event, and paying for a trailing read per burst is a cost with no reader.
   *
   * `defer` is for reconciling a write this user just confirmed. That read cannot be dropped: the in-flight
   * one was issued before the write committed, so it cannot carry the result, and nothing would ever ask
   * again — leaving the mutation's own "done" rendered over the rows it just changed.
   *
   * A bulk delete drops either way: that path owns `items` while it runs and reconciles itself when it settles.
   */
  const silentReload = (options?: { whenBusy?: "drop" | "defer" }): void => {
    if (bulkDeleteInFlightRef.current) return;
    if (reloadingRef.current) {
      if (options?.whenBusy === "defer") pendingSilentReloadRef.current = true;
      return;
    }
    loadItems({ silent: true });
  };

  return {
    rawState: state,
    state: boundaryState,
    items,
    pagination,
    paginationActions: { hasPrev, hasNext, goPrev, goNext },
    problem,
    selectedIds,
    setSelectedIds,
    toggleSelect,
    clearSelection,
    markDeleted,
    navigateTo,
    reload,
    silentReload,
    deleteItem,
    deleteFailed,
    deleteError,
    setDeleteError,
    handleDeleteErrorRefresh,
    peekId,
    setPeekId,
    bulkDelete: handleBulkDelete,
    listContainerRef,
    selectionAnnouncement,
    refreshAnnouncement: refreshed ? copy.refreshed() : "",
  };
}
