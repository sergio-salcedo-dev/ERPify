"use client";

import { useTranslations } from "next-intl";
import { useEffect, useId, useRef, useState, type KeyboardEvent, type ReactNode } from "react";
import { SlidersHorizontal, X } from "lucide-react";
import { cn } from "@/components/cn";
import { Input } from "@/components/ui/input";
import { Button } from "@/components/ui/button";
import { CorrelationIdChip, DateField, FormField } from "@/components/erpify";
import { useDateTimeProvider } from "@/context/shared/date-time-provider/infrastructure/useDateTimeProvider";
import { isUuid } from "@/context/shared/uuid/infrastructure/isUuid";
import { useDebouncedValue } from "@/context/shared/search/infrastructure/useDebouncedValue";
import { AuditLevel } from "@/context/backoffice/audit/domain/AuditEntry";
import {
  AUDIT_ACTOR_TYPES,
  AUDIT_LEVEL_VALUES,
  countPanelFilters,
  hasActiveAuditFilter,
  type AuditFilter,
} from "@/app/backoffice/audit/_lib/auditFilter";
import { toAuditFilters } from "@/app/backoffice/audit/_lib/auditSearchCriteria";
import { useFocusFallback } from "@/context/shared/keyboard/application/useFocusFallback";
import { useAuditLabels } from "./useAuditLabels";

const FILTER_DEBOUNCE_MS = 250;

/**
 * The toggle's accessible name. The badge beside it counts only what the collapsed panel hides — its
 * documented contract — but whether ANYTHING is filtering is a different question, and this is what
 * answers it: the correlation axis has no panel control (the row pivot is its only entry point), so a
 * name derived from the panel count alone announces a filtered list as a plain "Filters".
 */
function useFilterToggleLabel(panelCount: number, filtering: boolean): string {
  const t = useTranslations("audit");
  if (panelCount > 0) return t("filter.openCount", { count: panelCount });
  return filtering ? t("filter.openActive") : t("filter.open");
}

function useLevelSegments(): ReadonlyArray<{ value: string; label: string }> {
  const t = useTranslations("audit");
  const labels: Record<string, string> = {
    [AuditLevel.Activity]: t("level.activity"),
    [AuditLevel.Security]: t("level.security"),
    [AuditLevel.Change]: t("level.change"),
  };
  return AUDIT_LEVEL_VALUES.map((value) => ({ value, label: labels[value] ?? t("level.all") }));
}

/** The debounced text axes (id/text inputs); a clicked level and actorType push immediately. */
interface TextDraft {
  from: string;
  to: string;
  actorId: string;
  resourceType: string;
  resourceId: string;
  action: string;
}

/**
 * Why a value in a box is not filtering, or why it can find nothing. The criteria leave out an id or a
 * date that is not complete, so without these words the box shows a filter that the list does not have.
 * The box being typed in is not judged until the reader leaves it.
 */
function useNotAppliedReasons(
  draft: TextDraft,
  edited: keyof TextDraft | null,
): Partial<Record<keyof TextDraft, string>> {
  const t = useTranslations("audit");
  const dates = useDateTimeProvider();
  const from = dates.parseDdMmYyyy(draft.from.trim());
  const to = dates.parseDdMmYyyy(draft.to.trim());
  const reasons: Partial<Record<keyof TextDraft, string>> = {};

  for (const axis of ["actorId", "resourceId"] as const) {
    const id = draft[axis].trim();
    if (id && !isUuid(id)) reasons[axis] = t("filter.idIncomplete");
  }
  if (draft.from.trim() && !from) reasons.from = t("filter.dateInvalid");
  if (draft.to.trim() && !to) reasons.to = t("filter.dateInvalid");
  if (from && to && to < from && edited !== "from") reasons.to = t("filter.rangeReversed");

  if (edited) delete reasons[edited];
  return reasons;
}

const SELECT_CLASS =
  "border-border bg-background text-foreground focus-visible:ring-ring h-9 any-pointer-coarse:h-11 w-full rounded-md border px-2 text-sm focus-visible:ring-2 focus-visible:outline-none";

/*
 * The reason under a box appears when the box loses the focus, which is when the mouse goes down on the next
 * control. Its height is reserved, so that control is still under the pointer when the button comes up. On one
 * row the dates give the space back with a margin and the toolbar holds it, which keeps the row centred on the
 * boxes; a wrapped row stays clear of the reason above it.
 */
const DATE_BOX_CLASS = "w-36 min-h-25 any-pointer-coarse:min-h-27 sm:-mb-9";
const TOOLBAR_RESERVE_CLASS = "sm:gap-y-8 sm:pb-9";
const ID_BOX_CLASS = "min-h-21 any-pointer-coarse:min-h-23";

interface AuditFilterBarProps {
  filter: AuditFilter;
  onPatch: (patch: Partial<AuditFilter>) => void;
  onReset: () => void;
  /** Optional leading controls (density) shared on the toolbar row. */
  leading?: ReactNode;
}

function textDraftOf(filter: AuditFilter): TextDraft {
  return {
    from: filter.from,
    to: filter.to,
    actorId: filter.actorId,
    resourceType: filter.resourceType,
    resourceId: filter.resourceId,
    action: filter.action,
  };
}

/** The segment a key leads to, or null for a key that is not the group's. Either end leads to the other. */
function segmentReachedBy(key: string, from: number, count: number): number | null {
  switch (key) {
    case "ArrowRight":
    case "ArrowDown":
      return (from + 1) % count;
    case "ArrowLeft":
    case "ArrowUp":
      return (from - 1 + count) % count;
    case "Home":
      return 0;
    case "End":
      return count - 1;
    default:
      return null;
  }
}

interface LevelCommit {
  /** Filters by the level at once. */
  now: (level: string) => void;
  /** Filters by the level once the reader has stopped on it. */
  whenSettled: (level: string) => void;
  /** Forgets the level that was waiting. */
  cancel: () => void;
}

/**
 * Each level that is filtered by is a read of the log, and a read that is itself audited: the arrows pass over
 * levels nobody asked for, so theirs waits. What is waiting is measured against the URL when its time comes.
 */
function useLevelCommit(level: string, onPatch: AuditFilterBarProps["onPatch"]): LevelCommit {
  const timer = useRef<ReturnType<typeof setTimeout> | undefined>(undefined);
  const latest = useRef({ level, onPatch });
  useEffect(() => {
    latest.current = { level, onPatch };
  });
  useEffect(() => () => clearTimeout(timer.current), []);

  const cancel = (): void => clearTimeout(timer.current);
  return {
    now: (next) => {
      cancel();
      onPatch({ level: next });
    },
    whenSettled: (next) => {
      cancel();
      timer.current = setTimeout(() => {
        if (latest.current.level !== next) latest.current.onPatch({ level: next });
      }, FILTER_DEBOUNCE_MS);
    },
    cancel,
  };
}

/**
 * The level as a radio group: one stop for the Tab key, and the arrows move the choice inside it. Buttons
 * with the radio role bring none of that keyboard themselves.
 */
function LevelFilter({
  value,
  onChange,
  onReach,
}: Readonly<{
  value: string;
  onChange: (level: string) => void;
  onReach: (level: string) => void;
}>) {
  const t = useTranslations("audit");
  const segments = useLevelSegments();
  const groupRef = useRef<HTMLDivElement>(null);
  // The URL may hold a level that no segment stands for; the group still needs a way in.
  const tabStop = Math.max(
    0,
    segments.findIndex((segment) => segment.value === value),
  );

  const onKeyDown = (event: KeyboardEvent, index: number): void => {
    if (event.altKey || event.ctrlKey || event.metaKey || event.shiftKey) return;
    const reached = segmentReachedBy(event.key, index, segments.length);
    if (reached === null) return;
    event.preventDefault();
    groupRef.current?.querySelectorAll<HTMLButtonElement>("[role=radio]")[reached]?.focus();
    onReach(segments[reached].value);
  };

  return (
    <div
      ref={groupRef}
      role="radiogroup"
      aria-label={t("level.name")}
      className="audit-filter-bar__level border-border inline-flex rounded-md border p-0.5"
      data-testid="audit-filter-bar__level"
    >
      {segments.map((segment, index) => {
        const active = value === segment.value;
        return (
          <button
            key={segment.value || "all"}
            type="button"
            role="radio"
            aria-checked={active}
            tabIndex={index === tabStop ? 0 : -1}
            onClick={() => onChange(segment.value)}
            onKeyDown={(event) => onKeyDown(event, index)}
            className={cn(
              "rounded px-3 py-1 text-xs font-medium transition-colors any-pointer-coarse:min-h-11",
              active
                ? "bg-primary text-primary-foreground"
                : "text-muted-foreground hover:text-foreground",
            )}
            data-testid={`audit-filter-bar__level-${segment.value || "all"}`}
          >
            {segment.label}
          </button>
        );
      })}
    </div>
  );
}

/**
 * The audit filter surface: an always-visible bar (segmented level + inclusive date range + a
 * collapsible-panel toggle with an active-count badge) over a panel holding the lower-frequency axes
 * (actor type/id, resource type/id, action). All state is owned upstream in URL params; this is pure
 * representation. Text axes are debounced so typing stays instant and the cursor only resets once the
 * value settles, and so is a level reached with the arrows; a clicked level and the actor type commit
 * immediately. The collapsible inline panel mirrors the
 * established list-filter pattern (accessible `aria-expanded`/`inert`), not a portal popover.
 */
export function AuditFilterBar({
  filter,
  onPatch,
  onReset,
  leading,
}: Readonly<AuditFilterBarProps>) {
  const t = useTranslations("audit");
  const labels = useAuditLabels();
  const panelId = useId();
  const panelCount = countPanelFilters(filter);
  // An incomplete id opens the panel too, or its reason would be hidden.
  const [open, setOpen] = useState<boolean>(
    panelCount > 0 || Boolean(filter.actorId || filter.resourceId),
  );
  const barRef = useRef<HTMLElement>(null);
  // "Clear filters" and the button of the correlation leave the screen with what they clear, once the URL says so.
  const filterKey = JSON.stringify(filter);
  const [clearingKey, setClearingKey] = useState<string | null>(null);
  const focusFallback = useFocusFallback(barRef, clearingKey === filterKey);
  const holdWhileClearing = (): void => {
    focusFallback.hold();
    setClearingKey(filterKey);
  };

  // Local mirror of the text axes: typing stays instant while the URL write (and cursor reset) is
  // debounced. Re-seeded via the getDerivedState-during-render idiom when the URL changes externally
  // (Reset, a pivot) so external state always wins.
  const [draft, setDraft] = useState<TextDraft>(() => textDraftOf(filter));
  const externalKey = JSON.stringify(textDraftOf(filter));
  const [prevExternalKey, setPrevExternalKey] = useState(externalKey);
  if (externalKey !== prevExternalKey) {
    setPrevExternalKey(externalKey);
    setDraft(textDraftOf(filter));
  }

  const [edited, setEdited] = useState<keyof TextDraft | null>(null);
  const notApplied = useNotAppliedReasons(draft, edited);

  const debounced = useDebouncedValue(draft, FILTER_DEBOUNCE_MS);
  // A value whose delay has just elapsed can still be waiting to render when Reset clears the boxes.
  // Only what the boxes still show is committed, or the cleared text would come back.
  const settled = debounced === draft;
  useEffect(() => {
    if (!settled) return;
    const patch: Partial<AuditFilter> = {};
    for (const key of Object.keys(debounced) as Array<keyof TextDraft>) {
      if (debounced[key] !== filter[key]) patch[key] = debounced[key];
    }
    if (Object.keys(patch).length > 0) onPatch(patch);
    // Only the debounced value drives this; `filter`/`onPatch` are read as the latest closure.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [debounced, settled]);

  const setText = (field: keyof TextDraft, value: string): void => {
    setEdited(field);
    setDraft((prev) => ({ ...prev, [field]: value }));
  };
  const stopEditing = (): void => setEdited(null);

  const commitLevel = useLevelCommit(filter.level, onPatch);

  const handleReset = (): void => {
    commitLevel.cancel();
    holdWhileClearing();
    setDraft(
      textDraftOf({
        ...filter,
        from: "",
        to: "",
        actorId: "",
        resourceType: "",
        resourceId: "",
        action: "",
      }),
    );
    onReset();
  };

  const canReset = hasActiveAuditFilter(filter);
  const toggleLabel = useFilterToggleLabel(panelCount, toAuditFilters(filter).length > 0);

  return (
    <section
      ref={barRef}
      tabIndex={-1}
      className="audit-filter-bar outline-none"
      aria-label={t("filter.name")}
      data-testid="audit-filter-bar"
    >
      <div
        className={cn(
          "audit-filter-bar__toolbar flex flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-center",
          TOOLBAR_RESERVE_CLASS,
        )}
      >
        {leading ? (
          <div className="audit-filter-bar__leading flex items-center">{leading}</div>
        ) : null}

        <LevelFilter
          value={filter.level}
          onChange={commitLevel.now}
          onReach={commitLevel.whenSettled}
        />

        <div className="audit-filter-bar__dates flex items-start gap-2">
          <div className={DATE_BOX_CLASS} onBlur={stopEditing}>
            <DateField
              name="audit-filter-from"
              label={t("filter.from")}
              value={draft.from}
              onChange={(next) => setText("from", next)}
              error={notApplied.from}
              testId="audit-filter-bar__from"
            />
          </div>
          <div className={DATE_BOX_CLASS} onBlur={stopEditing}>
            <DateField
              name="audit-filter-to"
              label={t("filter.to")}
              value={draft.to}
              onChange={(next) => setText("to", next)}
              error={notApplied.to}
              testId="audit-filter-bar__to"
            />
          </div>
        </div>

        <Button
          type="button"
          variant="outline"
          size="sm"
          onClick={() => setOpen((prev) => !prev)}
          aria-expanded={open}
          aria-controls={panelId}
          aria-label={toggleLabel}
          title={toggleLabel}
          className="audit-filter-bar__toggle any-pointer-coarse:min-h-11"
          data-testid="audit-filter-bar__toggle"
        >
          <SlidersHorizontal className="size-3.5" aria-hidden="true" />
          <span>{t("filter.open")}</span>
          {panelCount > 0 ? (
            <span
              className="bg-primary text-primary-foreground ml-1 inline-flex h-5 min-w-5 items-center justify-center rounded-full px-1.5 text-xs font-medium"
              aria-hidden="true"
              data-testid="audit-filter-bar__count"
            >
              {panelCount}
            </span>
          ) : null}
        </Button>

        {filter.correlationId ? (
          <span
            className="audit-filter-bar__correlation inline-flex items-center gap-1.5"
            data-testid="audit-filter-bar__correlation"
          >
            <span className="text-text-subtle text-xs">{t("filter.correlation")}</span>
            <CorrelationIdChip id={filter.correlationId} />
            <Button
              type="button"
              variant="ghost"
              size="sm"
              onClick={() => {
                holdWhileClearing();
                onPatch({ correlationId: "" });
              }}
              aria-label={t("filter.clearCorrelation")}
              title={t("filter.clearCorrelation")}
              data-testid="audit-filter-bar__correlation-clear"
            >
              <X className="size-3.5" aria-hidden="true" />
            </Button>
          </span>
        ) : null}

        {canReset ? (
          <Button
            type="button"
            variant="ghost"
            size="sm"
            onClick={handleReset}
            className="audit-filter-bar__reset"
            data-testid="audit-filter-bar__reset"
            title={t("filter.clear")}
          >
            {t("filter.clear")}
          </Button>
        ) : null}
      </div>

      <section
        id={panelId}
        aria-label={t("filter.panel")}
        aria-hidden={!open}
        inert={open ? undefined : true}
        className="audit-filter-bar__panel grid transition-[grid-template-rows] duration-200 ease-out"
        style={{ gridTemplateRows: open ? "1fr" : "0fr" }}
        data-testid="audit-filter-bar__panel"
      >
        <div className="overflow-hidden">
          <div className="border-border bg-muted/20 mt-3 grid grid-cols-1 gap-3 rounded-md border p-3 sm:grid-cols-2 lg:grid-cols-3">
            <FormField name="audit-filter-actor-type" label={t("filter.actorType")}>
              <select
                className={SELECT_CLASS}
                value={filter.actorType}
                onChange={(event) => onPatch({ actorType: event.target.value })}
                aria-label={t("filter.actorType")}
                data-testid="audit-filter-bar__actor-type"
              >
                <option value="">{t("filter.anyActor")}</option>
                {AUDIT_ACTOR_TYPES.map((type) => (
                  <option key={type} value={type}>
                    {labels.actorType(type).text}
                  </option>
                ))}
              </select>
            </FormField>
            <FormField
              name="audit-filter-actor-id"
              label={t("filter.actorId")}
              error={notApplied.actorId}
              className={ID_BOX_CLASS}
            >
              <Input
                type="text"
                value={draft.actorId}
                onChange={(event) => setText("actorId", event.target.value)}
                onBlur={stopEditing}
                placeholder={t("filter.actorIdExample")}
                data-testid="audit-filter-bar__actor-id"
              />
            </FormField>
            <FormField name="audit-filter-action" label={t("filter.action")}>
              <Input
                type="text"
                value={draft.action}
                onChange={(event) => setText("action", event.target.value)}
                placeholder={t("filter.actionExample")}
                data-testid="audit-filter-bar__action"
              />
            </FormField>
            <FormField name="audit-filter-resource-type" label={t("filter.resourceType")}>
              <Input
                type="text"
                value={draft.resourceType}
                onChange={(event) => setText("resourceType", event.target.value)}
                placeholder={t("filter.resourceTypeExample")}
                data-testid="audit-filter-bar__resource-type"
              />
            </FormField>
            <FormField
              name="audit-filter-resource-id"
              label={t("filter.resourceId")}
              error={notApplied.resourceId}
              className={ID_BOX_CLASS}
            >
              <Input
                type="text"
                value={draft.resourceId}
                onChange={(event) => setText("resourceId", event.target.value)}
                onBlur={stopEditing}
                placeholder={t("filter.resourceIdExample")}
                data-testid="audit-filter-bar__resource-id"
              />
            </FormField>
          </div>
        </div>
      </section>
    </section>
  );
}
