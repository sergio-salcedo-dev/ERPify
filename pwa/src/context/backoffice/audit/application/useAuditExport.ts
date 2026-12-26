"use client";

import { useCallback, useEffect, useRef, useState } from "react";
import { container } from "@/context/shared/dependency-injection/infrastructure/Container";
import { problemOf } from "@/context/shared/error/infrastructure/problemOf";
import type { ProblemDetails } from "@/context/shared/error/domain/ProblemDetails";
import { saveFile } from "../infrastructure/saveFile";
import type { AuditTimelineExporter, AuditTimelineQuery } from "../domain/AuditTimelineExporter";

/** DI binding identifier — kept in lock-step with the audit bindings in `Container.ts`. */
const EXPORTER_KEY = "BackOfficeAuditTimelineExporter";

interface AuditExportOutcome {
  /** The query it answers, so an outcome is never shown over a different one. */
  queryKey: string;
  fileName: string | null;
  problem: ProblemDetails | null;
}

export interface AuditExportState {
  exporting: boolean;
  /** The file the current query was saved as; null before, and once the query changes. */
  fileName: string | null;
  /** Why the current query could not be exported; null on the same terms. */
  problem: ProblemDetails | null;
  /** Exports the query and saves the file. Ignored while an export is under way: each one is recorded by the API. */
  start: () => Promise<string | null>;
}

export function useAuditExport(query: AuditTimelineQuery): AuditExportState {
  const queryKey = JSON.stringify(query);
  const [exporting, setExporting] = useState(false);
  const [outcome, setOutcome] = useState<AuditExportOutcome | null>(null);
  const inFlight = useRef(false);
  const mounted = useRef(true);
  useEffect(() => {
    mounted.current = true;
    return () => {
      mounted.current = false;
    };
  }, []);

  const start = useCallback(async (): Promise<string | null> => {
    if (inFlight.current) return null;
    inFlight.current = true;
    setExporting(true);
    setOutcome(null);
    try {
      const file = await container.get<AuditTimelineExporter>(EXPORTER_KEY).export(query);
      if (!mounted.current) return null;
      saveFile(file);
      setOutcome({ queryKey, fileName: file.name, problem: null });
      return file.name;
    } catch (error) {
      if (mounted.current) setOutcome({ queryKey, fileName: null, problem: problemOf(error) });
      return null;
    } finally {
      inFlight.current = false;
      if (mounted.current) setExporting(false);
    }
  }, [query, queryKey]);

  const current = outcome?.queryKey === queryKey ? outcome : null;

  return {
    exporting,
    fileName: current?.fileName ?? null,
    problem: current?.problem ?? null,
    start,
  };
}
