"use client";

import { useEffect, useId } from "react";
import { useTranslations } from "next-intl";
import { Download } from "lucide-react";
import { ProblemDisplay, Spinner } from "@/components/erpify";
import { announce, ensureAnnouncer } from "@/components/erpify/liveAnnouncer";
import { Button } from "@/components/ui/button";
import { useAuditExport } from "../../application/useAuditExport";
import type { AuditTimelineQuery } from "../../domain/AuditTimelineExporter";

interface AuditExportProps {
  /** The filters and the order on screen: the file holds every entry they match, not the page shown. */
  query: AuditTimelineQuery;
}

/**
 * Downloads the entries on screen as a CSV file. The button stays focusable while it works, so a keyboard user is
 * not thrown back to the top of the page. What a problem says is the API's, or the catalogue's when no answer came.
 */
export function AuditExport({ query }: Readonly<AuditExportProps>) {
  const t = useTranslations("audit");
  const hintId = useId();
  const { exporting, fileName, problem, start } = useAuditExport(query);
  useEffect(ensureAnnouncer, []);

  const handleClick = async (): Promise<void> => {
    if (exporting) return;
    announce(t("export.pending"));
    const saved = await start();
    if (saved !== null) announce(t("export.done", { file: saved }));
  };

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
      {fileName === null ? null : (
        <p className="audit-export__done text-foreground text-sm" data-testid="audit-export__done">
          {t("export.done", { file: fileName })}
        </p>
      )}
      {problem === null ? null : <ProblemDisplay problem={problem} />}
    </div>
  );
}
