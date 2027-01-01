"use client";

import { useMemo, useRef, useState } from "react";
import { useTranslations } from "next-intl";
import { Button } from "@/components/ui/button";
import {
  AsyncBoundary,
  DensityToggle,
  EmptyState,
  LIST_DENSITY_STORAGE_KEY,
  isListDensity,
} from "@/components/erpify";
import { useStoredPreference } from "@/context/shared/storage/infrastructure/useStoredPreference";
import { SortDirection } from "@/context/shared/search/domain/SortDirection";
import { ViewStatus } from "@/context/shared/view-state/domain/ViewState";
import { useDateTimeProvider } from "@/context/shared/date-time-provider/infrastructure/useDateTimeProvider";
import type { DateTimeProvider } from "@/context/shared/date-time-provider/domain/DateTimeProvider";
import type { AuditEntry } from "@/context/backoffice/audit/domain/AuditEntry";
import { useAuditTimeline } from "@/context/backoffice/audit/application/useAuditTimeline";
import { useAuditEventDetail } from "@/context/backoffice/audit/application/useAuditEventDetail";
import { AuditExport } from "@/context/backoffice/audit/infrastructure/ui/AuditExport";
import { AuditFilterBar } from "@/context/backoffice/audit/infrastructure/ui/AuditFilterBar";
import {
  AuditTimelineTable,
  type AuditTimelineGroup,
} from "@/context/backoffice/audit/infrastructure/ui/AuditTimelineTable";
import { AuditTimelineSkeleton } from "@/context/backoffice/audit/infrastructure/ui/AuditTimelineSkeleton";
import { AuditPagination } from "@/context/backoffice/audit/infrastructure/ui/AuditPagination";
import { AuditEntryDrawer } from "@/context/backoffice/audit/infrastructure/ui/AuditEntryDrawer";
import { hasActiveAuditFilter } from "../_lib/auditFilter";
import { toAuditCriteria } from "../_lib/auditSearchCriteria";
import { groupEntriesByDay } from "../_lib/auditDayGroups";
import { AUDIT_PAGE_SIZE_DEFAULT, type AuditPageSize } from "../_lib/auditPaginate";
import { useAuditUrlState } from "../_lib/auditUrlState";

/** Day-divider groups for the grouped timeline table. */
function buildGroups(
  entries: ReadonlyArray<AuditEntry>,
  dates: DateTimeProvider,
): AuditTimelineGroup[] {
  return groupEntriesByDay(entries, (iso) => dates.formatIsoToLongDate(iso)).map((day) => ({
    key: day.label,
    header: day.label,
    entries: day.entries,
  }));
}

/**
 * The single audit investigation screen: filter bar + timeline + drawer, driven entirely by URL
 * state (shareable, no PII in storage). Read-only — there is no mutation surface (D5). The drawer
 * opens for the row deep-linked by `?entry` and lifts that row's diff on demand; a deep link to a row
 * outside the loaded page opens nothing and says so (the slim row is resolved from the page, not
 * refetched), and it opens once the reader reaches the page that holds it.
 */
export function AuditInvestigationScreen() {
  const t = useTranslations("audit");
  const dates = useDateTimeProvider();
  const url = useAuditUrlState();
  const [density, setDensity] = useStoredPreference(
    LIST_DENSITY_STORAGE_KEY,
    "compact",
    isListDensity,
  );
  // Page size and the keyset cursor (held in `useAuditTimeline`) are deliberately transient view
  // state, not URL params. The shareable unit of an investigation is the filtered query —
  // level / actor / resource / range — which already lives in the URL; a keyset cursor is an
  // opaque, prunable server token, so bookmarking "page 7" would rot once the pruner trims the tail.
  // A reloaded link therefore reopens page 1 of the same query, the predictable forensic behaviour.
  const [pageSize, setPageSize] = useState<AuditPageSize>(AUDIT_PAGE_SIZE_DEFAULT);

  const criteria = useMemo(
    () => toAuditCriteria(url.filter, url.direction, pageSize),
    [url.filter, url.direction, pageSize],
  );
  const exportQuery = useMemo(
    () => ({ filters: criteria.filters, sort: criteria.sort }),
    [criteria],
  );
  const hasActiveFilter = hasActiveAuditFilter(url.filter);

  const { state, entries, paginationActions, problem, reload } = useAuditTimeline({
    criteria,
    hasActiveFilter,
  });

  const containerRef = useRef<HTMLDivElement>(null);
  /** For a control that leaves the screen with what it changes: the focus moves to the screen first. */
  const focusScreenAnd = (act: () => void): void => {
    containerRef.current?.focus();
    act();
  };

  const toggleSort = (): void =>
    focusScreenAnd(() =>
      url.setDirection(
        url.direction === SortDirection.DESC ? SortDirection.ASC : SortDirection.DESC,
      ),
    );

  const activeEntry = url.entry ? (entries.find((entry) => entry.id === url.entry) ?? null) : null;

  const isEntryMissing =
    url.entry !== null &&
    activeEntry === null &&
    (state === ViewStatus.READY || state === ViewStatus.EMPTY);

  // Lift the open row's diff on demand — a sibling read to the slim timeline, so the keyset list never
  // carries a JSONB blob per row.
  const {
    detail,
    problem: detailProblem,
    retry: retryDetail,
  } = useAuditEventDetail(activeEntry?.id ?? null);

  const groups = useMemo(() => buildGroups(entries, dates), [entries, dates]);

  const followActor = (entry: AuditEntry): void =>
    url.patchFilter({ actorType: entry.actorType, actorId: entry.actorId ?? "" });
  const followCorrelation = (entry: AuditEntry): void =>
    url.patchFilter({ correlationId: entry.correlationId ?? "" });
  const followResource = (entry: AuditEntry): void =>
    url.patchFilter({ resourceType: entry.resourceType ?? "", resourceId: entry.resourceId ?? "" });

  return (
    <div
      ref={containerRef}
      tabIndex={-1}
      className="audit-investigation flex flex-col gap-4 outline-none"
      data-testid="audit-investigation"
    >
      <header className="audit-investigation__header flex flex-col gap-1">
        <h1 className="text-foreground text-2xl font-semibold tracking-tight">
          {t("screen.heading")}
        </h1>
        <p className="text-muted-foreground text-sm">{t("screen.subtitle")}</p>
      </header>

      <AuditFilterBar
        filter={url.filter}
        onPatch={url.patchFilter}
        onReset={url.reset}
        leading={
          <DensityToggle density={density} onDensityChange={setDensity} testId="audit-density" />
        }
      />

      <AuditExport query={exportQuery} />

      {isEntryMissing ? (
        <div
          className="audit-investigation__entry-missing border-border bg-card flex flex-wrap items-center gap-x-3 gap-y-2 rounded-md border px-3 py-2 text-sm"
          data-testid="audit-investigation__entry-missing"
        >
          <p className="min-w-0 flex-1 basis-60" role="status">
            {t("screen.entryMissing")}
          </p>
          <Button
            type="button"
            variant="outline"
            size="sm"
            onClick={() => focusScreenAnd(url.closeEntry)}
            aria-label={t("screen.entryMissingDismiss")}
            title={t("screen.entryMissingDismiss")}
            data-testid="audit-investigation__entry-missing-dismiss"
          >
            {t("screen.entryMissingDismiss")}
          </Button>
        </div>
      ) : null}

      <AsyncBoundary
        state={state}
        data={entries}
        error={problem ?? undefined}
        loading={
          <AuditTimelineSkeleton rows={Math.min(pageSize, 8)} testId="audit-timeline-skeleton" />
        }
        emptyVariant="first-run"
        emptyHeading={t("screen.emptyHeading")}
        emptyDescription={t("screen.emptyDescription")}
        errorAction={
          <Button
            type="button"
            variant="outline"
            size="sm"
            onClick={() => focusScreenAnd(() => void reload())}
            title={t("screen.retry")}
            data-testid="audit-timeline__retry"
          >
            {t("screen.retry")}
          </Button>
        }
      >
        {(rows) =>
          rows.length === 0 ? (
            <EmptyState
              variant="filtered-to-zero"
              heading={t("screen.noMatchHeading")}
              description={t("screen.noMatchDescription")}
              action={
                <Button
                  type="button"
                  variant="outline"
                  size="sm"
                  onClick={() => focusScreenAnd(url.reset)}
                >
                  {t("filter.clear")}
                </Button>
              }
            />
          ) : (
            <>
              <AuditTimelineTable
                groups={groups}
                density={density}
                direction={url.direction}
                onToggleSort={toggleSort}
                onRowActivate={(entry) => url.openEntry(entry.id)}
                activeEntryId={url.entry}
                onFollowActor={followActor}
                onFollowCorrelation={followCorrelation}
                onFollowResource={followResource}
                testId="audit-timeline"
              />
              <AuditPagination
                pageSize={pageSize}
                hasPrev={paginationActions.hasPrev}
                hasNext={paginationActions.hasNext}
                onPrev={() => focusScreenAnd(paginationActions.goPrev)}
                onNext={() => focusScreenAnd(paginationActions.goNext)}
                onPageSizeChange={(next) => focusScreenAnd(() => setPageSize(next))}
              />
            </>
          )
        }
      </AsyncBoundary>

      <AuditEntryDrawer
        entry={activeEntry}
        open={activeEntry !== null}
        onClose={url.closeEntry}
        detail={detail ?? undefined}
        detailProblem={detailProblem ?? undefined}
        onRetryDetail={retryDetail}
        onFollowActor={followActor}
        onFollowCorrelation={followCorrelation}
        onFollowResource={followResource}
      />
    </div>
  );
}
