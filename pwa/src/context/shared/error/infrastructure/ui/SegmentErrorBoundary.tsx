"use client";

import { useEffect } from "react";
import { useTranslations } from "next-intl";
import { AlertTriangle, RefreshCw } from "lucide-react";
import { CopyButton } from "@/components/erpify";
import { Button } from "@/components/ui/button";
import { ErrorTelemetryScope } from "@/context/shared/error/domain/ErrorTelemetryScope";
import { IconTone } from "@/context/shared/error/domain/IconTone";
import { NodeEnv } from "@/context/shared/environment/domain/NodeEnv";
import { telemetry } from "@/context/shared/observability/infrastructure";
import { cn } from "@/components/cn";
import { ERROR_ACTION_BTN_CLASSES, ErrorActions } from "./ErrorActions";
import { ErrorScreen } from "./ErrorScreen";

interface SegmentErrorBoundaryProps {
  error: Error & { digest?: string };
  /** Next.js boundary `reset()` — re-renders the failing subtree without a navigation. */
  reset: () => void;
}

/**
 * Branded UI for Next.js's segment-level `error.tsx` boundary (HTTP 500).
 *
 * The Next convention file at `app/error.tsx` is a thin re-export of this
 * component. All three security-critical pieces live here so a future
 * refactor cannot accidentally relax them in only one place:
 *
 *  - `error.message` is gated behind `NODE_ENV === DEVELOPMENT` so
 *    production never leaks the original throw to the browser.
 *  - The dev-only console error is also gated.
 *  - The opaque digest is surfaced with a `<CopyButton>` for support
 *    (it's a Next-generated correlation hash, not a source-leaking
 *    string).
 *
 * The matching production redaction policy is locked by
 * `tests/app/error-redaction.test.tsx`.
 */
export function SegmentErrorBoundary({ error, reset }: Readonly<SegmentErrorBoundaryProps>) {
  const t = useTranslations("errors");
  useEffect(() => {
    // Route the caught render error through the Telemetry port (diagnostics,
    // never user-facing). The console adapter owns env-gating — it emits in
    // dev/staging and stays silent in prod — and a future Sentry/Datadog
    // adapter slots in behind the same port, owning PII/secret scrubbing
    // before any 3rd-party transmission. This is independent of the browser
    // redaction below, which keeps `error.message` out of the prod DOM.
    telemetry.error("segment error boundary caught", {
      scope: ErrorTelemetryScope.SEGMENT,
      cause: error,
    });
  }, [error]);

  const isDev = process.env.NODE_ENV === NodeEnv.DEVELOPMENT;

  return (
    <ErrorScreen
      testIdPrefix="error-page"
      status={t("unexpected.status")}
      title={t("unexpected.title")}
      description={t("unexpected.description")}
      icon={AlertTriangle}
      iconTone={IconTone.DESTRUCTIVE}
      mainRole="alert"
      extras={
        <>
          {isDev && error?.message ? (
            <pre
              className="error-page__details bg-muted text-foreground border-border mb-4 max-h-40 overflow-auto rounded-md border p-3 text-left font-mono text-xs whitespace-pre-wrap sm:max-h-48 sm:p-4"
              data-testid="error-page__details"
            >
              {error.message}
            </pre>
          ) : null}

          {error?.digest ? (
            <div
              className="error-page__digest border-border bg-muted/40 flex flex-col items-center justify-center gap-2 rounded-md border p-3 sm:flex-row"
              data-testid="error-page__digest"
            >
              <span className="error-page__digest-label text-muted-foreground text-[11px] font-medium tracking-wider uppercase sm:text-xs">
                {t("errorId")}
              </span>
              <code
                className="error-page__digest-value text-foreground max-w-full font-mono text-[11px] break-all select-all sm:text-xs"
                data-testid="error-page__digest-value"
              >
                {error.digest}
              </code>
              <CopyButton
                value={error.digest}
                label={t("copy")}
                copiedLabel={t("copied")}
                errorLabel={t("copyFailed")}
                size="xs"
                variant="ghost"
                iconOnly
                className="error-page__digest-copy data-[copy-status=copied]:[&_svg]:text-success-strong"
                testId="error-page__digest-copy"
              />
            </div>
          ) : null}
        </>
      }
      actions={
        <>
          <Button
            type="button"
            size="lg"
            onClick={() => reset()}
            title={t("unexpected.retryHint")}
            aria-label={t("actions.retry")}
            data-testid="error-page__retry"
            className={cn(ERROR_ACTION_BTN_CLASSES, "error-page__retry")}
          >
            <RefreshCw className="size-4" aria-hidden="true" />
            {t("actions.retry")}
          </Button>
          <ErrorActions primaryVariant="outline" />
        </>
      }
    />
  );
}
