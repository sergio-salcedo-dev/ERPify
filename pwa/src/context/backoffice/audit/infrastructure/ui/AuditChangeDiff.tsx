"use client";

import { useState } from "react";
import { ArrowRight, CircleDashed, Lock, Minus, Plus, type LucideIcon } from "lucide-react";
import { cn } from "@/components/cn";
import { CopyButton, TruncatedText } from "@/components/erpify";
import {
  AuditWriteOperation,
  ChangeKind,
  changeKind,
  isAuditSealedValue,
  type AuditChanges,
  type AuditFieldChange,
  type AuditFieldValue,
} from "@/context/backoffice/audit/domain/AuditChange";
import { useSurfaceTranslations } from "@/context/shared/i18n/infrastructure/ui/useSurfaceTranslations";
import { useAuditLabels } from "./useAuditLabels";

/** Past this many fields the diff collapses to the first {@link COLLAPSE_VISIBLE} with a reveal toggle. */
const COLLAPSE_THRESHOLD = 8;
const COLLAPSE_VISIBLE = 6;
/** Past this many characters a value wraps in {@link TruncatedText} and offers a copy affordance. */
const LONG_VALUE_LENGTH = 40;

interface AuditChangeDiffProps {
  changes: AuditChanges;
  operation?: AuditWriteOperation;
  className?: string;
  testId?: string;
}

interface FieldRow {
  field: string;
  change: AuditFieldChange;
  kind: ChangeKind;
}

const KIND_TEXT_TONE: Readonly<Record<ChangeKind, string>> = {
  [ChangeKind.Added]: "text-success-strong",
  [ChangeKind.Removed]: "text-danger-strong",
  [ChangeKind.Changed]: "text-muted-foreground",
  [ChangeKind.Empty]: "text-muted-foreground",
};

const KIND_ICON: Readonly<Record<ChangeKind, LucideIcon>> = {
  [ChangeKind.Added]: Plus,
  [ChangeKind.Removed]: Minus,
  [ChangeKind.Changed]: ArrowRight,
  [ChangeKind.Empty]: CircleDashed,
};

/**
 * The snapshot header for a CREATE or DELETE write, sourced from the entry's own `operation` rather
 * than inferred from the rows — an update that only fills previously-empty fields must never read as
 * a CREATE. No entry for `Updated`: an in-place write is not a snapshot of either end of the record's
 * life, so it carries no header at all.
 */
function useSnapshotHeader(operation: AuditWriteOperation | undefined): string | null {
  const t = useSurfaceTranslations("history");
  if (operation === AuditWriteOperation.Created) return t("diff.initialState");
  if (operation === AuditWriteOperation.Deleted) return t("diff.finalState");
  return null;
}

/**
 * Field-by-field write diff for a `change` audit row, fed the decoded `metadata.changes`. Four states
 * carried on a **non-colour** channel (WCAG 1.4.1): a text marker + glyph for added / removed /
 * changed / not-set, with colour only reinforcing. Every captured field is rendered, empty ones
 * included — a field that was present and unpopulated is evidence, and this view is the only place
 * it surfaces. Large diffs collapse so the drawer layout holds; empty fields sort last so collapsing
 * never hides a populated one behind them.
 *
 * The optional snapshot header («Initial state» / «Final state before deletion») is sourced from the
 * entry's own `operation`, never inferred from the rows: an update that only fills previously-empty
 * fields must read as a change, not a CREATE. An entry with no `operation` (an older row, or a write
 * path that does not stamp one) renders no header — silence over a guess.
 *
 * SECURITY (load-bearing): every value is untrusted input (an editable bank name) rendered as a React
 * text child (auto-escaped). NEVER `dangerouslySetInnerHTML`/`innerHTML`; no value feeds `href`/`src`.
 * Mirror of `MetadataBlock`'s escaping stance.
 */
export function AuditChangeDiff({
  changes,
  operation,
  className,
  testId,
}: Readonly<AuditChangeDiffProps>) {
  const t = useSurfaceTranslations("history");
  const rows: FieldRow[] = orderedRows(changes);
  const [expanded, setExpanded] = useState(false);
  const snapshotHeader = useSnapshotHeader(operation);

  if (rows.length === 0) {
    return (
      <div className={cn("flex flex-col gap-2", className)} data-testid={testId}>
        <SnapshotHeader header={snapshotHeader} testId={testId} />
        <p className="text-muted-foreground text-xs">{t("diff.none")}</p>
      </div>
    );
  }

  const collapsible = rows.length > COLLAPSE_THRESHOLD;
  const visibleRows = collapsible && !expanded ? rows.slice(0, COLLAPSE_VISIBLE) : rows;
  const hiddenCount = rows.length - visibleRows.length;
  const showMore = t("diff.showMore", { count: hiddenCount });

  return (
    <div className={cn("audit-change-diff flex flex-col gap-2", className)} data-testid={testId}>
      <SnapshotHeader header={snapshotHeader} testId={testId} />

      <dl className="flex flex-col gap-2.5">
        {visibleRows.map((row) => (
          <DiffField key={row.field} row={row} testId={idOf(testId, `field-${row.field}`)} />
        ))}
      </dl>

      {collapsible ? (
        <button
          type="button"
          onClick={() => setExpanded((prev) => !prev)}
          className="text-foreground hover:text-accent-hover self-start text-xs font-medium underline-offset-2 any-pointer-coarse:min-h-11 hover:underline"
          data-testid={idOf(testId, "toggle")}
          title={expanded ? t("diff.hideFields") : showMore}
        >
          {expanded ? t("diff.showLess") : showMore}
        </button>
      ) : null}
    </div>
  );
}

function SnapshotHeader({ header, testId }: Readonly<{ header: string | null; testId?: string }>) {
  if (!header) return null;
  return (
    <p className="text-muted-foreground text-xs font-medium" data-testid={idOf(testId, "snapshot")}>
      {header}
    </p>
  );
}

function DiffField({ row, testId }: Readonly<{ row: FieldRow; testId?: string }>) {
  const { field, change, kind } = row;
  const typeHint = useTypeHint(change);
  const label = useAuditLabels().field(field);
  return (
    <div
      className="grid grid-cols-[10rem_1fr] items-start gap-2"
      data-testid={testId}
      data-kind={kind}
    >
      <dt className="flex flex-col gap-0.5">
        <span className="text-foreground text-sm font-medium break-words" lang={label.lang}>
          {label.text}
        </span>
        <span className="text-muted-foreground inline-flex flex-wrap items-center gap-1 text-2xs">
          <code className="font-mono break-all">{field}</code>
          {typeHint === null ? null : (
            <>
              <span aria-hidden="true">·</span>
              <span>{typeHint}</span>
            </>
          )}
        </span>
        <KindMarker kind={kind} />
      </dt>
      <dd className="text-foreground text-sm break-words">
        <ChangeValue change={change} kind={kind} />
      </dd>
    </div>
  );
}

function useKindMarker(kind: ChangeKind): string {
  const t = useSurfaceTranslations("history");
  switch (kind) {
    case ChangeKind.Added:
      return t("diff.added");
    case ChangeKind.Removed:
      return t("diff.removed");
    case ChangeKind.Changed:
      return t("diff.changed");
    case ChangeKind.Empty:
      return t("diff.notSet");
  }
}

function KindMarker({ kind }: Readonly<{ kind: ChangeKind }>) {
  const marker = useKindMarker(kind);
  const Icon = KIND_ICON[kind];
  return (
    <span
      className={cn("inline-flex items-center gap-1 text-2xs font-medium", KIND_TEXT_TONE[kind])}
    >
      <Icon className="size-3" aria-hidden="true" />
      {marker}
    </span>
  );
}

/**
 * Renders the before/after for a field: a single value for add/remove, `old → new` for a change, and
 * a single sentinel for a field that never held one — never `old → new` over two empties, which
 * would read as a modification that did not happen. Exhaustive on {@link ChangeKind} so a fifth
 * state is a compile error here rather than a silent fall-through to the change arm.
 */
function ChangeValue({ change, kind }: Readonly<{ change: AuditFieldChange; kind: ChangeKind }>) {
  switch (kind) {
    case ChangeKind.Added:
      return <ScalarValue value={change.new} />;
    case ChangeKind.Removed:
    case ChangeKind.Empty:
      return <ScalarValue value={change.old} />;
    case ChangeKind.Changed:
      return (
        <span className="inline-flex flex-wrap items-center gap-1.5">
          <ScalarValue value={change.old} />
          <ArrowRight className="text-muted-foreground size-3.5 flex-none" aria-hidden="true" />
          <ScalarValue value={change.new} />
        </span>
      );
  }
}

/**
 * One scalar, rendered as escaped React text. `null` reads as a sentinel «— (empty)»; the empty
 * string reads as «(empty string)» — the two are never collapsed. A flag is worded in the reader's language. A long value wraps in
 * `TruncatedText` (full string stays in the DOM) and offers a copy affordance.
 */
function ScalarValue({ value }: Readonly<{ value: AuditFieldValue }>) {
  const t = useSurfaceTranslations("history");
  if (isAuditSealedValue(value)) {
    return (
      <span className="text-muted-foreground inline-flex items-center gap-1 italic">
        <Lock className="size-3" aria-hidden="true" />
        {t("diff.sealed")}
      </span>
    );
  }
  if (value === null) {
    return <span className="text-muted-foreground italic">{t("diff.empty")}</span>;
  }
  if (value === "") {
    return <span className="text-muted-foreground italic">{t("diff.emptyString")}</span>;
  }
  if (typeof value === "boolean") return <span>{value ? t("diff.yes") : t("diff.no")}</span>;
  const text = String(value);
  if (text.length > LONG_VALUE_LENGTH) {
    return (
      <span className="inline-flex max-w-full items-start gap-1">
        <TruncatedText
          value={text}
          lines={2}
          openOnRowFocus={false}
          className="font-mono text-xs"
        />
        <CopyButton
          value={text}
          iconOnly
          size="sm"
          variant="ghost"
          label={t("diff.copyValue")}
          title={t("diff.copyValue")}
        />
      </span>
    );
  }
  return <span className="break-words">{text}</span>;
}

/**
 * Every captured field, with the empty ones last. The wire order is Doctrine's field-metadata order,
 * not a business order, so nothing forensic is lost by re-sorting — while keeping empty fields ahead
 * of populated ones would let them fill the collapsed window and hide real values behind a toggle.
 * The sort is stable, so fields keep their relative order inside each group.
 */
function orderedRows(changes: AuditChanges): FieldRow[] {
  const rows = Object.entries(changes).map(([field, change]) => ({
    field,
    change,
    kind: changeKind(change),
  }));
  const isEmpty = (row: FieldRow) => row.kind === ChangeKind.Empty;
  return [...rows.filter((row) => !isEmpty(row)), ...rows.filter(isEmpty)];
}

/**
 * The field-type hint shown next to the label, derived from whichever side carries a value. A field
 * that never held one has no derivable type — the diff carries no schema — so it reports `null` and
 * the caller omits the segment rather than printing a placeholder that asserts nothing.
 */
function useTypeHint(change: AuditFieldChange): string | null {
  const t = useSurfaceTranslations("history");
  const present = change.new ?? change.old;
  if (present === null) return null;
  if (isAuditSealedValue(present)) return t("diff.type.encrypted");
  switch (typeof present) {
    case "string":
      return t("diff.type.text");
    case "number":
      return t("diff.type.number");
    case "boolean":
      return t("diff.type.boolean");
    default:
      return typeof present;
  }
}

function idOf(testId: string | undefined, suffix: string): string | undefined {
  return testId ? `${testId}__${suffix}` : undefined;
}
