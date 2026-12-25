"use client";

import { useId, useLayoutEffect, useRef, useState, type RefObject } from "react";
import Link from "next/link";
import { ChevronDown, ChevronRight, ExternalLink, History } from "lucide-react";
import { ProblemDisplay, Spinner } from "@/components/erpify";
import { Button } from "@/components/ui/button";
import { buttonVariants } from "@/components/ui/button-variants";
import { cn } from "@/components/cn";
import { useCan } from "@/context/shared/access/application/useCan";
import { Permission } from "@/context/shared/access/domain/Permission";
import { dateTimeProvider } from "@/context/shared/date-time-provider/infrastructure";
import { HttpStatus } from "@/context/shared/http-client/domain/HttpStatus";
import { safeHref } from "@/context/shared/navigation/domain/safeHref";
import { isUuid } from "@/context/shared/uuid/infrastructure/isUuid";
import { ViewStatus } from "@/context/shared/view-state/domain/ViewState";
import type { AuditEntry } from "@/context/backoffice/audit/domain/AuditEntry";
import type { AuditedRecord } from "@/context/backoffice/audit/domain/AuditedRecord";
import { humanizeAuditAction } from "@/context/backoffice/audit/application/humanizeAuditAction";
import {
  auditTrailHrefFor,
  auditedRecord,
} from "@/context/backoffice/audit/application/recordHistory";
import { useAuditEventDetail } from "@/context/backoffice/audit/application/useAuditEventDetail";
import {
  useRecordHistory,
  type RecordHistoryState,
} from "@/context/backoffice/audit/application/useRecordHistory";
import { ActorChip } from "./ActorChip";
import { AuditChangesBody, AuditChangesFailure } from "./AuditChangesBody";

interface RecordHistoryProps extends AuditedRecord {
  /**
   * What tells one state of the record from the next — its `updatedAt`. When it moves while the
   * history is on screen the section says so and waits to be asked before reading again.
   */
  revision?: string;
  /** The surface this history belongs to (`bank-history`); every element's test id derives from it. */
  testIdPrefix: string;
  className?: string;
}

/**
 * The change history of ONE audited record, for the page that shows that record: who changed what,
 * and when, newest first, without leaving for the audit screen and filtering by hand.
 *
 * It reads the same two audit routes the audit screen reads, so it shows nothing that screen does not
 * show to the same person — an erased actor, a sealed or withheld field and an unreadable diff render
 * through the same components. Only a session holding `auditTrail.read` gets the section: for anyone
 * else it is absent and NO request leaves, rather than a section that answers 403. The check here is
 * what keeps a refused request off the wire; what protects the data is the API's own.
 *
 * Every read of the audit trail is written to the audit trail, so nothing here reads without a
 * gesture. The section starts closed; the list and each entry's diff are read once, on their first
 * opening, and stay loaded while hidden; a write to the record raises a notice instead of a re-read.
 * A different record starts over, closed.
 */
export function RecordHistory({
  resourceType,
  resourceId,
  revision,
  testIdPrefix,
  className,
}: Readonly<RecordHistoryProps>) {
  const mayReadAuditTrail = useCan(Permission.AUDIT_TRAIL_READ);
  const record = auditedRecord(resourceType, resourceId);

  // The API answers a malformed id with a 422, so one that is not a UUID becomes neither a request
  // nor a link.
  if (!mayReadAuditTrail || record.resourceType === "" || !isUuid(record.resourceId)) return null;

  return (
    <RecordHistorySection
      key={`${record.resourceType}:${record.resourceId}`}
      record={record}
      revision={revision}
      testIdPrefix={testIdPrefix}
      className={className}
    />
  );
}

function RecordHistorySection({
  record,
  revision,
  testIdPrefix,
  className,
}: Readonly<{
  record: AuditedRecord;
  revision?: string;
  testIdPrefix: string;
  className?: string;
}>) {
  const headingId = useId();
  const bodyId = useId();
  const toggleRef = useRef<HTMLButtonElement>(null);
  const [open, setOpen] = useState(false);
  const [everOpened, setEverOpened] = useState(false);
  const Chevron = open ? ChevronDown : ChevronRight;

  return (
    <section
      className={cn(
        "record-history border-border bg-card flex flex-col gap-3 rounded-lg border p-4",
        className,
      )}
      aria-labelledby={headingId}
      data-testid={`${testIdPrefix}__section`}
    >
      <header className="record-history__header flex flex-wrap items-center justify-between gap-2">
        <h2
          id={headingId}
          className="text-foreground flex items-center gap-1.5 text-sm font-semibold"
        >
          <History className="text-text-subtle size-4" aria-hidden="true" />
          History
        </h2>
        <div className="flex flex-wrap items-center gap-2">
          <Link
            href={safeHref(auditTrailHrefFor(record))}
            // The audit screen reads the trail as it loads; prefetching it would do so on every
            // visit to this page, with no gesture.
            prefetch={false}
            className={cn(buttonVariants({ variant: "ghost", size: "sm" }))}
            data-icon="inline-end"
            aria-label="Open in audit log"
            title="Open the audit log filtered to this record"
            data-testid={`${testIdPrefix}__audit-link`}
          >
            Open in audit log
            <ExternalLink className="size-3.5" aria-hidden="true" />
          </Link>
          <Button
            ref={toggleRef}
            type="button"
            variant="outline"
            size="sm"
            onClick={() => {
              setOpen((shown) => !shown);
              setEverOpened(true);
            }}
            aria-expanded={open}
            aria-controls={bodyId}
            aria-label={open ? "Hide history" : "Show history"}
            title={open ? "Hide this record's change history" : "Show this record's change history"}
            data-testid={`${testIdPrefix}__toggle`}
          >
            <Chevron className="size-3.5" aria-hidden="true" />
            {open ? "Hide history" : "Show history"}
          </Button>
        </div>
      </header>

      {/* Mounted on the first opening and kept while hidden, so hiding and showing reads nothing. */}
      <div id={bodyId} hidden={!open} className={cn(open && "flex flex-col gap-3")}>
        {everOpened ? (
          <RecordHistoryList
            record={record}
            revision={revision}
            testIdPrefix={testIdPrefix}
            sectionToggleRef={toggleRef}
          />
        ) : null}
      </div>
    </section>
  );
}

function RecordHistoryList({
  record,
  revision,
  testIdPrefix,
  sectionToggleRef,
}: Readonly<{
  record: AuditedRecord;
  revision?: string;
  testIdPrefix: string;
  sectionToggleRef: RefObject<HTMLButtonElement | null>;
}>) {
  const history = useRecordHistory(record, revision);
  const entryToggleIdBase = useId();
  const loadMoreRef = useRef<HTMLButtonElement>(null);
  const shownBeforeMoreRef = useRef<number | null>(null);
  const { loadingMore, entries } = history;

  // "Load more" is disabled while it works and gone when nothing remains, so the focus it held is
  // handed on once the page arrives: to the first entry it brought, else back to the control, else
  // to the section's own.
  //
  // A LAYOUT effect, because the hand-off is read from a ref the press writes. A passive effect
  // belongs to its render but runs later: the one of the render before the press can still be
  // pending when the press happens, and it would then find the ref set, see that render's
  // `loadingMore` (false), and spend the hand-off before the load had started. A layout effect
  // has always run by the time its commit can be pressed on.
  useLayoutEffect(() => {
    const shownBefore = shownBeforeMoreRef.current;
    if (loadingMore || shownBefore === null) return;
    shownBeforeMoreRef.current = null;
    const firstNew = entries[shownBefore];
    const target =
      (firstNew ? document.getElementById(`${entryToggleIdBase}-${firstNew.id}`) : null) ??
      loadMoreRef.current ??
      sectionToggleRef.current;
    target?.focus();
  }, [loadingMore, entries, entryToggleIdBase, sectionToggleRef]);

  // Both controls disappear with what they answer, so the focus moves before they do.
  const rereadFromTheTop = (): void => {
    sectionToggleRef.current?.focus();
    history.reload();
  };

  return (
    <>
      {/* The section's one live region: it carries the list's state, so no entry declares its own. */}
      <output
        className="record-history__summary text-muted-foreground block text-xs"
        data-testid={`${testIdPrefix}__summary`}
      >
        {summaryOf(history)}
      </output>

      {history.stale ? (
        <div
          className="record-history__stale border-border bg-bg-subtle flex flex-wrap items-center justify-between gap-2 rounded-md border px-3 py-2"
          data-testid={`${testIdPrefix}__stale`}
        >
          <p className="text-foreground text-xs">
            This record changed since the history was loaded.
          </p>
          <Button
            type="button"
            variant="outline"
            size="sm"
            onClick={rereadFromTheTop}
            aria-label="Reload history"
            title="Read this record's change history again"
            data-testid={`${testIdPrefix}__reload`}
          >
            Reload history
          </Button>
        </div>
      ) : null}

      {history.status === ViewStatus.ERROR && history.problem ? (
        <ProblemDisplay
          problem={history.problem}
          action={
            // A withdrawn permission answers the same to every retry.
            history.problem.status === HttpStatus.FORBIDDEN ? undefined : (
              <Button
                type="button"
                variant="outline"
                size="sm"
                onClick={rereadFromTheTop}
                aria-label="Retry"
                title="Load the history again"
                data-testid={`${testIdPrefix}__retry`}
              >
                Retry
              </Button>
            )
          }
        />
      ) : null}

      {entries.length > 0 ? (
        <ol
          className="record-history__entries flex flex-col"
          data-testid={`${testIdPrefix}__entries`}
        >
          {entries.map((entry) => (
            <RecordHistoryEntry
              key={entry.id}
              entry={entry}
              toggleId={`${entryToggleIdBase}-${entry.id}`}
              testIdPrefix={testIdPrefix}
            />
          ))}
        </ol>
      ) : null}

      {history.moreProblem ? <ProblemDisplay problem={history.moreProblem} /> : null}

      {history.truncated ? (
        <p className="text-muted-foreground text-xs" data-testid={`${testIdPrefix}__truncated`}>
          Earlier changes exist but could not be loaded here. Open the audit log to see them.
        </p>
      ) : null}

      {history.hasMore ? (
        <div className="record-history__more flex justify-center">
          <Button
            ref={loadMoreRef}
            type="button"
            variant="outline"
            size="sm"
            onClick={() => {
              // Only a load that started owes a hand-off; one refused as already busy changes nothing.
              if (history.loadMore()) shownBeforeMoreRef.current = entries.length;
            }}
            disabled={loadingMore}
            aria-label="Load more"
            title="Load earlier changes"
            data-testid={`${testIdPrefix}__load-more`}
          >
            {loadingMore ? <Spinner /> : null}
            {loadingMore ? "Loading…" : "Load more"}
          </Button>
        </div>
      ) : null}
    </>
  );
}

/** The state of the list in words — what the section's live region announces as it changes. */
function summaryOf(history: RecordHistoryState): string {
  if (history.status === ViewStatus.LOADING) return "Loading history…";
  // The problem surface is an alert of its own; a second sentence here would be read twice.
  if (history.status === ViewStatus.ERROR) return "";
  if (history.status === ViewStatus.EMPTY) return "No changes have been recorded for this record.";
  if (history.loadingMore) return "Loading earlier changes…";

  const shown = history.entries.length;
  const noun = shown === 1 ? "change" : "changes";
  if (history.truncated) return `Showing the ${shown} most recent ${noun}.`;
  return history.hasMore
    ? `Showing the ${shown} most recent ${noun}. Earlier ones are available.`
    : `Showing all ${shown} ${noun}.`;
}

function RecordHistoryEntry({
  entry,
  toggleId,
  testIdPrefix,
}: Readonly<{ entry: AuditEntry; toggleId: string; testIdPrefix: string }>) {
  const [expanded, setExpanded] = useState(false);
  const [everExpanded, setEverExpanded] = useState(false);
  const panelId = useId();
  const Chevron = expanded ? ChevronDown : ChevronRight;

  return (
    <li
      className="record-history__entry border-border flex flex-col gap-2 border-t py-3 first:border-t-0 first:pt-0 last:pb-0"
      data-testid={`${testIdPrefix}__entry-${entry.id}`}
    >
      <div className="flex flex-wrap items-start justify-between gap-x-4 gap-y-1">
        <div className="flex min-w-0 flex-col gap-0.5">
          <span className="text-foreground text-sm font-medium">
            {humanizeAuditAction(entry.action)}
          </span>
          <code className="text-text-subtle font-mono text-xs break-all">{entry.action}</code>
        </div>
        <time dateTime={entry.occurredOn} className="text-muted-foreground text-xs">
          {dateTimeProvider.formatIsoToLocalDateTime(entry.occurredOn)}
          <span className="text-text-subtle">
            {" "}
            · {dateTimeProvider.formatIsoToRelative(entry.occurredOn)}
          </span>
        </time>
      </div>
      <ActorChip
        actorType={entry.actorType}
        actorId={entry.actorId}
        actorErased={entry.actorErased}
        testId={`${testIdPrefix}__actor-${entry.id}`}
      />
      <div>
        <Button
          id={toggleId}
          type="button"
          variant="ghost"
          size="sm"
          onClick={() => {
            setExpanded((shown) => !shown);
            setEverExpanded(true);
          }}
          aria-expanded={expanded}
          aria-controls={panelId}
          aria-label={expanded ? "Hide changes" : "Show changes"}
          title={expanded ? "Hide what this entry changed" : "Show what this entry changed"}
          data-testid={`${testIdPrefix}__toggle-${entry.id}`}
        >
          <Chevron className="size-3.5" aria-hidden="true" />
          {expanded ? "Hide changes" : "Show changes"}
        </Button>
      </div>
      {/* Read on the first opening and kept while hidden, so hiding and showing reads nothing. */}
      <div id={panelId} hidden={!expanded}>
        {everExpanded ? (
          <RecordHistoryChanges entryId={entry.id} testIdPrefix={testIdPrefix} />
        ) : null}
      </div>
    </li>
  );
}

/**
 * The diff of one entry, read only once its row is opened: the timeline row is slim on purpose, and
 * each read of an event is itself written to the audit trail, so a page of entries is not a page of
 * reads nobody asked for.
 */
function RecordHistoryChanges({
  entryId,
  testIdPrefix,
}: Readonly<{ entryId: string; testIdPrefix: string }>) {
  const { detail, problem, retry } = useAuditEventDetail(entryId);

  if (problem) {
    return (
      <AuditChangesFailure
        problem={problem}
        onRetry={retry}
        testId={`${testIdPrefix}__changes-${entryId}`}
      />
    );
  }
  if (detail === null) {
    return (
      <p
        className="text-muted-foreground flex items-center gap-1.5 text-xs"
        data-testid={`${testIdPrefix}__changes-loading-${entryId}`}
      >
        <Spinner />
        {"Loading changes…"}
      </p>
    );
  }
  return <AuditChangesBody detail={detail} testId={`${testIdPrefix}__diff-${entryId}`} />;
}
