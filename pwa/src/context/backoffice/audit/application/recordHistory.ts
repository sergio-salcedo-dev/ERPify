import { Routes } from "@/context/shared/routing/domain/Routes";
import { SortDirection } from "@/context/shared/search/domain/SortDirection";
import { isUuid } from "@/context/shared/uuid/infrastructure/isUuid";
import { AuditLevel } from "../domain/AuditEntry";
import type { AuditTimelineCriteria } from "../domain/AuditTimelineRepository";

/** One audited record, named the way `audit_log` names it: its resource type and its id. */
export interface AuditedRecord {
  resourceType: string;
  resourceId: string;
}

/** Entries per request of a record's history; further ones arrive on demand through the next link. */
export const RECORD_HISTORY_PAGE_SIZE = 10;

/**
 * A record can be asked about only when both halves of its name are usable: the API refuses a
 * malformed id with a 422, so an id that is not a UUID never becomes a request or a link.
 */
export function isAddressableRecord(record: AuditedRecord): boolean {
  return record.resourceType.trim() !== "" && isUuid(record.resourceId);
}

/**
 * The first page of one record's change history, newest first: the timeline narrowed to that record
 * and to the `change` level, which is the level only the change-capture listener writes. The reads of
 * the record (`activity`) share its resource name and are left to the audit screen.
 */
export function recordHistoryCriteria(record: AuditedRecord): AuditTimelineCriteria {
  return {
    filters: [
      { field: "resourceType", operator: "eq", value: record.resourceType },
      { field: "resourceId", operator: "eq", value: record.resourceId },
      { field: "level", operator: "eq", value: AuditLevel.Change },
    ],
    sort: { field: "occurredOn", direction: SortDirection.DESC },
    limit: RECORD_HISTORY_PAGE_SIZE,
  };
}

/**
 * The audit screen narrowed to one record — every level, so it shows more than the history section
 * does. Its filter state is the query string, under the names `useAuditUrlState` reads. Null when the
 * record cannot be addressed, so a caller renders no link rather than one that filters by nothing.
 */
export function auditTrailHrefFor(record: AuditedRecord): string | null {
  if (!isAddressableRecord(record)) return null;
  const resourceType = encodeURIComponent(record.resourceType);
  const resourceId = encodeURIComponent(record.resourceId);
  return `${Routes.BACKOFFICE}/audit?resourceType=${resourceType}&resourceId=${resourceId}`;
}
