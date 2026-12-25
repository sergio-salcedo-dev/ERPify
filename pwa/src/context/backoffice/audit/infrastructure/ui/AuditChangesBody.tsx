"use client";

import { ProblemDisplay } from "@/components/erpify";
import { Button } from "@/components/ui/button";
import type { ProblemDetails } from "@/context/shared/error/domain/ProblemDetails";
import { HttpStatus } from "@/context/shared/http-client/domain/HttpStatus";
import type { AuditEventDetail } from "@/context/backoffice/audit/domain/AuditChange";
import { useSurfaceTranslations } from "@/context/shared/i18n/infrastructure/ui/useSurfaceTranslations";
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
  const t = useSurfaceTranslations("history");
  if (detail.changesUnreadable) {
    return <UnreadableAuditChanges testId={`${testId}--unreadable`} />;
  }
  if (detail.metadata.changes === undefined) {
    return (
      <p className="text-muted-foreground text-xs" data-testid={`${testId}--absent`}>
        {t("changes.absent")}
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
  const t = useSurfaceTranslations("history");
  return (
    <p className="text-muted-foreground text-xs" data-testid={testId}>
      {t("changes.unreadable")}
    </p>
  );
}

interface AuditChangesFailureProps {
  problem: ProblemDetails;
  onRetry: () => void;
  /** Root of the failure's test ids: `--gone`, `--failed` and the retry control's `-retry`. */
  testId: string;
}

/**
 * A diff that could not be read, in the three ways that differ for the reader. The event is gone
 * (pruned between the list and the read): nothing to retry. The read is forbidden (the permission was
 * withdrawn mid-session): a retry cannot succeed. Anything else may pass, so it offers one — an
 * explicit one, because each read of an event is recorded.
 */
export function AuditChangesFailure({
  problem,
  onRetry,
  testId,
}: Readonly<AuditChangesFailureProps>) {
  const t = useSurfaceTranslations("history");
  if (problem.status === HttpStatus.NOT_FOUND) {
    return (
      <p className="text-muted-foreground text-xs" data-testid={`${testId}--gone`}>
        {t("changes.gone")}
      </p>
    );
  }
  return (
    <div data-testid={`${testId}--failed`}>
      <ProblemDisplay
        problem={problem}
        action={
          problem.status === HttpStatus.FORBIDDEN ? undefined : (
            <Button
              type="button"
              variant="outline"
              size="sm"
              onClick={onRetry}
              aria-label={t("changes.retry")}
              title={t("changes.retryHint")}
              data-testid={`${testId}-retry`}
            >
              {t("changes.retry")}
            </Button>
          )
        }
      />
    </div>
  );
}
