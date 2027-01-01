"use client";

import { useId, useRef, type ReactNode, type Ref } from "react";
import { useTranslations } from "next-intl";
import { Footprints, GitBranch, Package } from "lucide-react";
import { Button } from "@/components/ui/button";
import { CopyButton, CorrelationIdChip, RecordSheet } from "@/components/erpify";
import { useDateTimeProvider } from "@/context/shared/date-time-provider/infrastructure/useDateTimeProvider";
import { AuditLevel, type AuditEntry } from "@/context/backoffice/audit/domain/AuditEntry";
import type { AuditEventDetail } from "@/context/backoffice/audit/domain/AuditChange";
import type { ProblemDetails } from "@/context/shared/error/domain/ProblemDetails";
import { AuditLevelBadge } from "./AuditLevelBadge";
import { ActorChip } from "./ActorChip";
import { ErasedResource } from "./ErasedResource";
import { AuditChangesBody, AuditChangesFailure, UnreadableAuditChanges } from "./AuditChangesBody";
import { MetadataBlock } from "./MetadataBlock";
import { useAuditLabels } from "./useAuditLabels";

interface AuditEntryDrawerProps {
  entry: AuditEntry | null;
  open: boolean;
  onClose: () => void;
  /**
   * The fetched event detail (`/audit/events/{id}`): carries the decoded `metadata` (with the diff
   * for a `change` row). Optional — until it loads, the diff/metadata sections say they are loading.
   * `ip`/`userAgent` are NOT part of the payload, so those rows say that this view does not show them.
   */
  detail?: AuditEventDetail;
  /** Why the detail could not be read. Shown where the detail would be, in place of the loading note. */
  detailProblem?: ProblemDetails;
  onRetryDetail?: () => void;
  onFollowActor?: (entry: AuditEntry) => void;
  onFollowCorrelation?: (entry: AuditEntry) => void;
  onFollowResource?: (entry: AuditEntry) => void;
}

/**
 * Read-only investigation detail in a `<RecordSheet>` drawer (never a separate page — the timeline
 * stays behind it). The only actions are **query pivots** (follow actor / correlation / resource,
 * which re-filter the same `audit_log`) and **copy**; there is no write path (D5). This drawer is the
 * complete keyboard equivalent of the row — every pivot and copy is reachable here — so no capability
 * is pointer-only.
 */
export function AuditEntryDrawer({
  entry,
  open,
  onClose,
  detail,
  detailProblem,
  onRetryDetail,
  onFollowActor,
  onFollowCorrelation,
  onFollowResource,
}: Readonly<AuditEntryDrawerProps>) {
  const labels = useAuditLabels();
  const title = entry ? labels.action(entry.action) : null;
  return (
    <RecordSheet
      open={open && entry !== null}
      onOpenChange={(next) => {
        if (!next) onClose();
      }}
      title={title ? <span lang={title.lang}>{title.text}</span> : ""}
      subtitle={entry?.action}
      testId="audit-entry-drawer"
    >
      {entry ? (
        <AuditEntryDrawerBody
          entry={entry}
          detail={detail}
          detailProblem={detailProblem}
          onRetryDetail={onRetryDetail}
          onFollowActor={onFollowActor}
          onFollowCorrelation={onFollowCorrelation}
          onFollowResource={onFollowResource}
        />
      ) : null}
    </RecordSheet>
  );
}

function AuditEntryDrawerBody({
  entry,
  detail,
  detailProblem,
  onRetryDetail,
  onFollowActor,
  onFollowCorrelation,
  onFollowResource,
}: Readonly<Omit<AuditEntryDrawerProps, "open" | "onClose"> & { entry: AuditEntry }>) {
  const t = useTranslations("audit");
  const dates = useDateTimeProvider();
  const action = useAuditLabels().action(entry.action);
  const changesRef = useRef<HTMLElement>(null);
  const metadataRef = useRef<HTMLElement>(null);
  const isChange = entry.level === AuditLevel.Change;
  const followActor = onFollowActor && entry.actorId !== null && !entry.actorErased;
  // Symmetrical to the actor guard above, and for the same reason: once an axis is erased its id is an
  // anonymisation pseudonym, so following it filters the trail by an identity that denotes nobody while
  // presenting it as a live reference. The compliance row of an identity erasure is exactly this case.
  const followResource =
    onFollowResource &&
    (entry.resourceType !== null || entry.resourceId !== null) &&
    !entry.resourceErased;

  // The button leaves with the failure it answers, so the section it is in takes the focus first.
  const retryDetail = (): void => {
    (isChange ? changesRef : metadataRef).current?.focus();
    onRetryDetail?.();
  };

  // A failed read is explained once, in the first section that waits on the detail; the other only says
  // that it has nothing to show.
  const failure = detailProblem ? (
    <AuditChangesFailure
      problem={detailProblem}
      onRetry={retryDetail}
      testId="audit-entry-drawer__detail"
    />
  ) : null;
  const pending = <Note testId="audit-entry-drawer__pending">{t("entry.loading")}</Note>;
  const unread = <Note testId="audit-entry-drawer__unread">{t("entry.unread")}</Note>;
  const withheld = <Note testId="audit-entry-drawer__withheld">{t("entry.withheld")}</Note>;
  const missingChanges = failure ?? pending;
  const missingMetadata = failure !== null && isChange ? unread : missingChanges;

  return (
    <div className="audit-entry-drawer flex flex-col gap-4">
      <div className="flex flex-wrap items-center gap-2">
        <AuditLevelBadge level={entry.level} />
        {followActor ? (
          <Button
            type="button"
            variant="outline"
            size="sm"
            onClick={() => onFollowActor?.(entry)}
            data-testid="audit-entry-drawer__follow-actor"
            title={t("pivot.actor")}
          >
            <Footprints className="size-3.5" aria-hidden="true" />
            {t("pivot.actor")}
          </Button>
        ) : null}
        <FollowCorrelation entry={entry} onFollow={onFollowCorrelation} />
        {followResource ? (
          <Button
            type="button"
            variant="outline"
            size="sm"
            onClick={() => onFollowResource?.(entry)}
            data-testid="audit-entry-drawer__follow-resource"
            title={t("pivot.resource")}
          >
            <Package className="size-3.5" aria-hidden="true" />
            {t("pivot.resource")}
          </Button>
        ) : null}
      </div>

      <Section title={t("entry.what")}>
        <Field label={t("entry.action")}>
          <span className="flex flex-col gap-0.5">
            <span lang={action.lang}>{action.text}</span>
            <span className="inline-flex items-center gap-1">
              <code className="text-text-subtle min-w-0 font-mono text-xs wrap-anywhere">
                {entry.action}
              </code>
            </span>
          </span>
        </Field>
        <Field label={t("entry.when")}>
          <span className="flex flex-col gap-0.5">
            <span>
              {dates.formatIsoToLocalDateTime(entry.occurredOn)}
              <span className="text-text-subtle">
                {" "}
                · {dates.formatIsoToRelative(entry.occurredOn)}
              </span>
            </span>
            <span className="inline-flex items-center gap-1">
              <code className="text-text-subtle min-w-0 font-mono text-xs break-all">
                {entry.occurredOn}
              </code>
              <CopyButton
                value={entry.occurredOn}
                iconOnly
                size="sm"
                variant="ghost"
                label={t("entry.copyInstant")}
                title={t("entry.copyInstant")}
              />
            </span>
          </span>
        </Field>
        <Field label={t("entry.id")}>
          <span className="inline-flex items-center gap-1">
            <code className="min-w-0 font-mono text-xs break-all">{entry.id}</code>
            <CopyButton
              value={entry.id}
              iconOnly
              size="sm"
              variant="ghost"
              label={t("entry.copyId")}
              title={t("entry.copyId")}
              testId="audit-entry-drawer__copy-id"
            />
          </span>
        </Field>
      </Section>

      <Section title={t("entry.who")}>
        <Field label={t("entry.actor")}>
          <ActorChip
            actorType={entry.actorType}
            actorId={entry.actorId}
            actorErased={entry.actorErased}
          />
        </Field>
        <Field label={t("entry.ip")}>{withheld}</Field>
        <Field label={t("entry.userAgent")}>{withheld}</Field>
      </Section>

      <Section title={t("entry.onWhat")}>
        <Field label={t("entry.resource")}>
          <ResourceValue entry={entry} />
        </Field>
      </Section>

      <Section title={t("entry.correlation")}>
        <Field label={t("entry.correlation")}>
          <CorrelationValue id={entry.correlationId} />
        </Field>
      </Section>

      {isChange ? (
        <Section title={t("entry.changes")} focusRef={changesRef}>
          {detail ? (
            <AuditChangesBody detail={detail} testId="audit-entry-drawer__diff" />
          ) : (
            missingChanges
          )}
        </Section>
      ) : null}

      <Section title={t("entry.metadata")} focusRef={metadataRef}>
        {!isChange && detail?.changesUnreadable ? (
          <UnreadableAuditChanges testId="audit-entry-drawer__diff--unreadable" />
        ) : null}
        {detail ? <MetadataBlock value={nonDiffMetadata(detail)} /> : missingMetadata}
      </Section>
    </div>
  );
}

/**
 * The metadata minus what the Changes section already renders: `changes` always, and `operation` only when
 * the diff is readable — its snapshot header is sourced from it. An unreadable diff shows no header, so the
 * write kind stays here rather than appearing nowhere.
 */
function nonDiffMetadata(detail: AuditEventDetail): Record<string, unknown> {
  const rest: Record<string, unknown> = {};
  for (const [key, value] of Object.entries(detail.metadata)) {
    const renderedAsDiff = key === "changes" || (key === "operation" && !detail.changesUnreadable);
    if (!renderedAsDiff) rest[key] = value;
  }
  return rest;
}

/**
 * `resourceType · resourceId` (id copyable, never a deep-link), the anonymized state when the axis has
 * been erased, or «—» when the entry references neither.
 */
function ResourceValue({ entry }: Readonly<{ entry: AuditEntry }>) {
  const t = useTranslations("audit");
  if (!entry.resourceType && !entry.resourceId) {
    return <span className="text-text-subtle">—</span>;
  }
  if (entry.resourceErased) return <ErasedResource resourceType={entry.resourceType} />;
  return (
    <span className="inline-flex items-center gap-1">
      {entry.resourceType ? (
        <span className="min-w-0 wrap-anywhere">{entry.resourceType}</span>
      ) : null}
      {entry.resourceId ? (
        <>
          {entry.resourceType ? <span className="text-text-subtle">·</span> : null}
          <code className="min-w-0 font-mono text-xs break-all">{entry.resourceId}</code>
          <CopyButton
            value={entry.resourceId}
            iconOnly
            size="sm"
            variant="ghost"
            label={t("table.copyResourceId")}
            title={t("table.copyResourceId")}
          />
        </>
      ) : null}
    </span>
  );
}

/** The correlation pivot, absent when the entry was stored without an id: there is nothing to follow. */
function FollowCorrelation({
  entry,
  onFollow,
}: Readonly<{ entry: AuditEntry; onFollow?: (entry: AuditEntry) => void }>) {
  const t = useTranslations("audit");
  if (!onFollow || entry.correlationId === null) return null;
  return (
    <Button
      type="button"
      variant="outline"
      size="sm"
      onClick={() => onFollow(entry)}
      data-testid="audit-entry-drawer__follow-correlation"
      title={t("pivot.correlation")}
    >
      <GitBranch className="size-3.5" aria-hidden="true" />
      {t("pivot.correlation")}
    </Button>
  );
}

/** The id chip, or «—» for an entry stored without one: an erasure leaves no key into the request logs. */
function CorrelationValue({ id }: Readonly<{ id: string | null }>) {
  if (id === null) return <span className="text-text-subtle">—</span>;
  return <CorrelationIdChip id={id} />;
}

/** Where a value would be, why there is none. */
function Note({ testId, children }: Readonly<{ testId: string; children: string }>) {
  return (
    <span className="text-text-subtle text-xs italic" data-testid={testId}>
      {children}
    </span>
  );
}

/** `focusRef` is for a section that takes the focus when a control inside it leaves; only then is it a landmark. */
function Section({
  title,
  focusRef,
  children,
}: Readonly<{ title: string; focusRef?: Ref<HTMLElement>; children: ReactNode }>) {
  const headingId = useId();
  return (
    <section
      ref={focusRef}
      tabIndex={focusRef ? -1 : undefined}
      aria-labelledby={focusRef ? headingId : undefined}
      className="audit-entry-drawer__section flex flex-col gap-2 outline-none"
    >
      <h3 id={headingId} className="text-text-subtle text-xs font-semibold tracking-wide uppercase">
        {title}
      </h3>
      <dl className="flex flex-col gap-2">{children}</dl>
    </section>
  );
}

function Field({ label, children }: Readonly<{ label: string; children: ReactNode }>) {
  return (
    <div className="grid grid-cols-[8rem_minmax(0,1fr)] items-start gap-2">
      <dt className="text-muted-foreground text-xs">{label}</dt>
      <dd className="text-foreground text-sm break-words">{children}</dd>
    </div>
  );
}
