import type { AuditTimelineCriteria } from "./AuditTimelineRepository";

/** What an export is made of: the timeline's filters and order, without a page. */
export type AuditTimelineQuery = Pick<AuditTimelineCriteria, "filters" | "sort">;

export interface AuditExportFile {
  readonly name: string;
  readonly content: Blob;
}

/** Every entry the query matches, as one file. It either holds them all or the promise rejects. */
export interface AuditTimelineExporter {
  export(query: AuditTimelineQuery): Promise<AuditExportFile>;
}
