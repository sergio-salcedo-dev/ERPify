import { Routes } from "@/context/shared/routing/domain/Routes";
import { SortDirection } from "@/context/shared/search/domain/SortDirection";
import { AuditLevel } from "../domain/AuditEntry";
import type { AuditedRecord } from "../domain/AuditedRecord";
import type { AuditTimelineCriteria } from "../domain/AuditTimelineRepository";

/** Entries per request of a record's history; further ones arrive on demand through the next link. */
export const RECORD_HISTORY_PAGE_SIZE = 10;

/** The record under the one spelling every use of it shares: a resource type without outer blanks. */
export function auditedRecord(resourceType: string, resourceId: string): AuditedRecord {
  return { resourceType: resourceType.trim(), resourceId };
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
 * does. Its filter state is the query string, under the names that screen reads.
 */
export function auditTrailHrefFor(record: AuditedRecord): string {
  const resourceType = encodeURIComponent(record.resourceType);
  const resourceId = encodeURIComponent(record.resourceId);
  return `${Routes.BACKOFFICE}/audit?resourceType=${resourceType}&resourceId=${resourceId}`;
}
