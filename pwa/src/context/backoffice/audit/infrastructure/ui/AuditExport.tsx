"use client";

import { useEffect, useId } from "react";
import { useLocale, useTranslations } from "next-intl";
import { Download } from "lucide-react";
import { ProblemDisplay, Spinner } from "@/components/erpify";
import { announce, ensureAnnouncer } from "@/components/erpify/liveAnnouncer";
import { Button } from "@/components/ui/button";
import { Locale } from "@/context/shared/i18n/domain/Locale";
import { type AuditExportOutcome, useAuditExport } from "../../application/useAuditExport";
import { type AuditTimelineQuery, CsvSeparator } from "../../domain/AuditTimelineExporter";

interface AuditExportProps {
  /** The filters and the order on screen: the file holds every entry they match, not the page shown. */
  query: AuditTimelineQuery;
}

/**
 * Downloads the entries on screen as a CSV file. The button stays focusable while it works, so a keyboard user is
 * not thrown back to the top of the page. What a problem says is the API's, or the catalogue's when no answer came.
 *
 * A spreadsheet opens a CSV file on its own locale's list separator, which in Spanish is the semicolon.
 */
export function AuditExport({ query }: Readonly<AuditExportProps>) {
  const t = useTranslations("audit");
  const hintId = useId();
  const separator = useLocale() === Locale.ES ? CsvSeparator.Semicolon : CsvSeparator.Comma;
  const { exporting, outcome, start } = useAuditExport(query, separator);
  useEffect(ensureAnnouncer, []);

  const doneText = ({ fileName, previousQuery }: AuditExportOutcome): string | null => {
    if (fileName === null) return null;
    return previousQuery
      ? t("export.donePrevious", { file: fileName })
      : t("export.done", { file: fileName });
  };

  const handleClick = async (): Promise<void> => {
    if (exporting) return;
    announce(t("export.pending"));
    const ended = await start();
    if (ended === null) return;
    const said = doneText(ended) ?? (ended.previousQuery ? t("export.problemPrevious") : null);
    if (said !== null) announce(said);
  };

  const done = outcome === null ? null : doneText(outcome);

  return (
    <div className="audit-export flex flex-col gap-2" data-testid="audit-export">
      <div className="audit-export__control flex flex-col items-start gap-2 sm:flex-row sm:items-center">
        <Button
          type="button"
          variant="outline"
          size="sm"
          onClick={handleClick}
          aria-disabled={exporting || undefined}
          aria-describedby={hintId}
          className="audit-export__button any-pointer-coarse:min-h-11"
          data-testid="audit-export__button"
        >
          {exporting ? (
            <Spinner className="size-3.5" />
          ) : (
            <Download className="size-3.5" aria-hidden="true" />
          )}
          <span>{exporting ? t("export.pending") : t("export.action")}</span>
        </Button>
        <p id={hintId} className="audit-export__hint text-muted-foreground text-xs">
          {t("export.hint")}
        </p>
      </div>
      {done === null ? null : (
        <p className="audit-export__done text-foreground text-sm" data-testid="audit-export__done">
          {done}
        </p>
      )}
      {outcome?.problem && outcome.previousQuery ? (
        <p
          className="audit-export__previous text-foreground text-sm"
          data-testid="audit-export__previous"
        >
          {t("export.problemPrevious")}
        </p>
      ) : null}
      {outcome?.problem ? <ProblemDisplay problem={outcome.problem} /> : null}
    </div>
  );
}
