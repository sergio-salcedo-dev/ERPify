import type { AuditTimelineCriteria } from "./AuditTimelineRepository";

/** What an export is made of: the timeline's filters and order, without a page. */
export type AuditTimelineQuery = Pick<AuditTimelineCriteria, "filters" | "sort">;

export interface AuditExportFile {
  readonly name: string;
  readonly content: Blob;
}

/** What stands between two cells of the file, named as the API names it. */
export const CsvSeparator = {
  Comma: "comma",
  Semicolon: "semicolon",
} as const;
export type CsvSeparator = (typeof CsvSeparator)[keyof typeof CsvSeparator];

export interface AuditExportOptions {
  readonly separator: CsvSeparator;
  /** Gives the export up: the promise rejects and the request is dropped. */
  readonly signal?: AbortSignal;
}

/** Every entry the query matches, as one file. It either holds them all or the promise rejects. */
export interface AuditTimelineExporter {
  export(query: AuditTimelineQuery, options: AuditExportOptions): Promise<AuditExportFile>;
}
