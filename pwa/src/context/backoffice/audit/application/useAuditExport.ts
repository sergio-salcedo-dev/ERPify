"use client";

import { useCallback, useEffect, useRef, useState } from "react";
import { container } from "@/context/shared/dependency-injection/infrastructure/Container";
import { problemOf } from "@/context/shared/error/infrastructure/problemOf";
import type { ProblemDetails } from "@/context/shared/error/domain/ProblemDetails";
import { saveFile } from "../infrastructure/saveFile";
import type {
  AuditTimelineExporter,
  AuditTimelineQuery,
  CsvSeparator,
} from "../domain/AuditTimelineExporter";

/** DI binding identifier — kept in lock-step with the audit bindings in `Container.ts`. */
const EXPORTER_KEY = "BackOfficeAuditTimelineExporter";

/** How one export ended: with a saved file or with the reason there is none. */
export interface AuditExportOutcome {
  fileName: string | null;
  problem: ProblemDetails | null;
  /** The filters or the order on screen are no longer the ones this export was made with. */
  previousQuery: boolean;
}

export interface AuditExportState {
  exporting: boolean;
  /** The last export's outcome, until the next one starts. */
  outcome: AuditExportOutcome | null;
  /**
   * Exports the query and saves the file. Answers null when there is nothing to tell: an export is already under
   * way (each one is recorded by the API, so a second is ignored) or the person has left the screen.
   */
  start: () => Promise<AuditExportOutcome | null>;
}

export function useAuditExport(
  query: AuditTimelineQuery,
  separator: CsvSeparator,
): AuditExportState {
  const queryKey = JSON.stringify(query);
  const [exporting, setExporting] = useState(false);
  const [ended, setEnded] = useState<
    (Omit<AuditExportOutcome, "previousQuery"> & { queryKey: string }) | null
  >(null);
  const inFlight = useRef<AbortController | null>(null);
  const onScreen = useRef(queryKey);
  useEffect(() => {
    onScreen.current = queryKey;
  }, [queryKey]);
  useEffect(() => () => inFlight.current?.abort(), []);

  const start = useCallback(async (): Promise<AuditExportOutcome | null> => {
    if (inFlight.current !== null) return null;
    const request = new AbortController();
    inFlight.current = request;
    setExporting(true);
    setEnded(null);

    let fileName: string | null = null;
    let problem: ProblemDetails | null = null;
    try {
      const file = await container
        .get<AuditTimelineExporter>(EXPORTER_KEY)
        .export(query, { separator, signal: request.signal });
      if (request.signal.aborted) return null;
      saveFile(file);
      fileName = file.name;
    } catch (error) {
      if (request.signal.aborted) return null;
      problem = problemOf(error);
    } finally {
      inFlight.current = null;
    }

    setExporting(false);
    setEnded({ queryKey, fileName, problem });
    return { fileName, problem, previousQuery: onScreen.current !== queryKey };
  }, [query, queryKey, separator]);

  return {
    exporting,
    outcome:
      ended === null
        ? null
        : {
            fileName: ended.fileName,
            problem: ended.problem,
            previousQuery: ended.queryKey !== queryKey,
          },
    start,
  };
}
