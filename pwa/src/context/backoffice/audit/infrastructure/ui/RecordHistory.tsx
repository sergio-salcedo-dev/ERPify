"use client";

import { useId, useState } from "react";
import Link from "next/link";
import { ChevronDown, ChevronRight, ExternalLink, History } from "lucide-react";
import { ProblemDisplay, Spinner } from "@/components/erpify";
import { Button } from "@/components/ui/button";
import { buttonVariants } from "@/components/ui/button-variants";
import { cn } from "@/components/cn";
import { useCan } from "@/context/shared/access/application/useCan";
import { Permission } from "@/context/shared/access/domain/Permission";
import { dateTimeProvider } from "@/context/shared/date-time-provider/infrastructure";
import { safeHref } from "@/context/shared/navigation/domain/safeHref";
import { ViewStatus } from "@/context/shared/view-state/domain/ViewState";
import type { AuditEntry } from "@/context/backoffice/audit/domain/AuditEntry";
import { humanizeAuditAction } from "@/context/backoffice/audit/application/humanizeAuditAction";
import {
  auditTrailHrefFor,
  isAddressableRecord,
  type AuditedRecord,
} from "@/context/backoffice/audit/application/recordHistory";
import { useAuditEventDetail } from "@/context/backoffice/audit/application/useAuditEventDetail";
import {
  useRecordHistory,
  type RecordHistoryState,
} from "@/context/backoffice/audit/application/useRecordHistory";
import { ActorChip } from "./ActorChip";
import { AuditChangesBody } from "./AuditChangesBody";

interface RecordHistoryProps extends AuditedRecord {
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
 * It starts closed and reads nothing until opened: every read of the audit trail is written to the
 * audit trail, and a section that loaded with its page would record one for each visit to a business
 * record by anyone holding the permission.
 *
 * Mount it keyed by the record id, so moving between records drops the previous one's entries.
 */
export function RecordHistory({
  resourceType,
  resourceId,
  testIdPrefix,
  className,
}: Readonly<RecordHistoryProps>) {
  const mayReadAuditTrail = useCan(Permission.AUDIT_TRAIL_READ);
  const record: AuditedRecord = { resourceType, resourceId };

  if (!mayReadAuditTrail || !isAddressableRecord(record)) return null;

  return <RecordHistorySection record={record} testIdPrefix={testIdPrefix} className={className} />;
}

function RecordHistorySection({
  record,
  testIdPrefix,
  className,
}: Readonly<{ record: AuditedRecord; testIdPrefix: string; className?: string }>) {
  const headingId = useId();
  const bodyId = useId();
  const [open, setOpen] = useState(false);
  const auditTrailHref = auditTrailHrefFor(record);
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
          {auditTrailHref ? (
            <Link
              href={safeHref(auditTrailHref)}
              className={cn(buttonVariants({ variant: "ghost", size: "sm" }))}
              data-icon="inline-end"
              aria-label="Open in audit log"
              title="Open the audit log filtered to this record"
              data-testid={`${testIdPrefix}__audit-link`}
            >
              Open in audit log
              <ExternalLink className="size-3.5" aria-hidden="true" />
            </Link>
          ) : null}
          <Button
            type="button"
            variant="outline"
            size="sm"
            onClick={() => setOpen((shown) => !shown)}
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

      {/* Mounted only while open: reading the trail is itself recorded, so it waits to be asked for. */}
      <div id={bodyId} hidden={!open} className="flex flex-col gap-3">
        {open ? <RecordHistoryList record={record} testIdPrefix={testIdPrefix} /> : null}
      </div>
    </section>
  );
}

function RecordHistoryList({
  record,
  testIdPrefix,
}: Readonly<{ record: AuditedRecord; testIdPrefix: string }>) {
  const history = useRecordHistory(record);

  return (
    <>
      {/* The section's one live region: it carries the list's state, so no entry declares its own. */}
      <output
        className="record-history__summary text-muted-foreground block text-xs"
        data-testid={`${testIdPrefix}__summary`}
      >
        {summaryOf(history)}
      </output>

      {history.status === ViewStatus.ERROR && history.problem ? (
        <ProblemDisplay
          problem={history.problem}
          action={
            <Button
              type="button"
              variant="outline"
              size="sm"
              onClick={history.reload}
              aria-label="Retry"
              title="Load the history again"
              data-testid={`${testIdPrefix}__retry`}
            >
              Retry
            </Button>
          }
        />
      ) : null}

      {history.entries.length > 0 ? (
        <ol
          className="record-history__entries flex flex-col"
          data-testid={`${testIdPrefix}__entries`}
        >
          {history.entries.map((entry) => (
            <RecordHistoryEntry key={entry.id} entry={entry} testIdPrefix={testIdPrefix} />
          ))}
        </ol>
      ) : null}

      {history.moreProblem ? <ProblemDisplay problem={history.moreProblem} /> : null}

      {history.hasMore ? (
        <div className="record-history__more flex justify-center">
          <Button
            type="button"
            variant="outline"
            size="sm"
            onClick={history.loadMore}
            disabled={history.loadingMore}
            aria-label="Load more"
            title="Load earlier changes"
            data-testid={`${testIdPrefix}__load-more`}
          >
            {history.loadingMore ? <Spinner /> : null}
            {history.loadingMore ? "Loading…" : "Load more"}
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
  return history.hasMore
    ? `Showing the ${shown} most recent ${noun}. Earlier ones are available.`
    : `Showing all ${shown} ${noun}.`;
}

function RecordHistoryEntry({
  entry,
  testIdPrefix,
}: Readonly<{ entry: AuditEntry; testIdPrefix: string }>) {
  const [expanded, setExpanded] = useState(false);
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
          type="button"
          variant="ghost"
          size="sm"
          onClick={() => setExpanded((open) => !open)}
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
      <div id={panelId} hidden={!expanded}>
        {expanded ? <RecordHistoryChanges entryId={entry.id} testIdPrefix={testIdPrefix} /> : null}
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
  const { detail, failed } = useAuditEventDetail(entryId);

  if (failed) {
    return (
      <p
        className="text-muted-foreground text-xs"
        data-testid={`${testIdPrefix}__changes-failed-${entryId}`}
      >
        {"These changes could not be loaded. Hide and show them again to retry."}
      </p>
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
