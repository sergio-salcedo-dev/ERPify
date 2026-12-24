import type { AuditEventDetail } from "@/context/backoffice/audit/domain/AuditChange";
import { AuditChangeDiff } from "./AuditChangeDiff";

interface AuditChangesBodyProps {
  detail: AuditEventDetail;
  /** Root of the three surfaces' test ids: the diff itself, `--absent` and `--unreadable`. */
  testId: string;
}

/**
 * The diff of one fetched `change` event, in the three states it can take. A diff the client could not
 * read, or one the entry never stored, is said to be so — never rendered as an empty diff: "No changes
 * recorded" would claim the write changed nothing, which neither case shows.
 */
export function AuditChangesBody({ detail, testId }: Readonly<AuditChangesBodyProps>) {
  if (detail.changesUnreadable) {
    return <UnreadableAuditChanges testId={`${testId}--unreadable`} />;
  }
  if (detail.metadata.changes === undefined) {
    return (
      <p className="text-muted-foreground text-xs" data-testid={`${testId}--absent`}>
        {"No change record was stored with this entry."}
      </p>
    );
  }
  return (
    <AuditChangeDiff
      changes={detail.metadata.changes}
      operation={detail.metadata.operation}
      testId={testId}
    />
  );
}

/**
 * Shown wherever an unreadable `changes` would otherwise vanish: the client drops the value from the typed
 * metadata, so on any level the only trace of it is this notice.
 */
export function UnreadableAuditChanges({ testId }: Readonly<{ testId: string }>) {
  return (
    <p className="text-muted-foreground text-xs" data-testid={testId}>
      {"Diff unavailable — this change record cannot be shown."}
    </p>
  );
}
