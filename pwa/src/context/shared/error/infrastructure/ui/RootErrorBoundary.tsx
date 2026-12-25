"use client";

import { useEffect, useState } from "react";
import { NextIntlClientProvider, useTranslations } from "next-intl";
import { AlertTriangle, RefreshCw } from "lucide-react";
import { Button } from "@/components/ui/button";
import { ErrorTelemetryScope } from "@/context/shared/error/domain/ErrorTelemetryScope";
import { IconTone } from "@/context/shared/error/domain/IconTone";
import { Locale } from "@/context/shared/i18n/domain/Locale";
import {
  installationDefaultLocale,
  resolveLocale,
} from "@/context/shared/i18n/domain/resolveLocale";
import { documentLocale } from "@/context/shared/i18n/infrastructure/documentLocale";
import { readLocaleCookie } from "@/context/shared/i18n/infrastructure/localeCookie";
import { NodeEnv } from "@/context/shared/environment/domain/NodeEnv";
import { telemetry } from "@/context/shared/observability/infrastructure";
import { cn } from "@/components/cn";
import { ERROR_ACTION_BTN_CLASSES, ErrorActions } from "./ErrorActions";
import { ErrorScreen } from "./ErrorScreen";
import errorsEn from "../../../../../../messages/en/errors.json";
import errorsEs from "../../../../../../messages/es/errors.json";

interface RootErrorBoundaryProps {
  error: Error & { digest?: string };
  /** Next.js boundary `reset()` — re-renders the failing subtree without a navigation. */
  reset: () => void;
}

/** Only the namespace this screen speaks from: the boundary is loaded with every page. */
const ERRORS: Record<Locale, typeof errorsEn> = {
  [Locale.EN]: errorsEn,
  [Locale.ES]: errorsEs,
};

/**
 * The language of the document that crashed, read before this boundary replaces it. The provider of the
 * root layout went down with the layout, so the boundary has to answer for itself. A layout that crashed
 * on the server leaves a document declaring no language, and then the boundary asks what the server asks:
 * the stored choice, the browser's languages, the product's default.
 */
function crashedDocumentLocale(): Locale {
  const installationDefault = installationDefaultLocale(undefined);
  if (typeof document === "undefined") return installationDefault;
  return (
    documentLocale() ??
    resolveLocale({
      cookie: readLocaleCookie(),
      acceptLanguage: navigator.languages.join(","),
      installationDefault,
    })
  );
}

/**
 * Branded UI for Next.js's root `global-error.tsx` boundary — fires only
 * when `RootLayout` itself crashes, so this component owns the entire
 * document and renders its own `<html>` / `<body>` (the rest of the
 * error module gates its outer chrome via `withHeader={false}`).
 *
 * The Next convention file at `app/global-error.tsx` is a thin re-export
 * of this component. Same redaction guarantees as
 * `<SegmentErrorBoundary>`: `error.message` is gated to development only,
 * the digest stays visible because it's an opaque correlation hash.
 *
 * Dependencies are kept minimal here on purpose — the root layout has
 * already crashed once, so we want to avoid pulling extras (e.g. the
 * `<CopyButton>` clipboard shim) that could chain the failure.
 */
export function RootErrorBoundary({ error, reset }: Readonly<RootErrorBoundaryProps>) {
  useEffect(() => {
    // Last-resort observability hook, routed through the Telemetry port (a tiny
    // sink-agnostic singleton — safe to call even with a partially-broken DOM).
    // The console adapter owns env-gating (dev/staging on, prod silent) and a
    // future Sentry/Datadog adapter, owning PII/secret scrubbing, slots in
    // behind the same port. Independent of the browser redaction below, which
    // keeps `error.message` out of the prod DOM.
    telemetry.error("root layout crashed", { scope: ErrorTelemetryScope.ROOT, cause: error });
  }, [error]);

  const [locale] = useState(crashedDocumentLocale);

  return (
    <html lang={locale}>
      <body className="bg-background min-h-screen">
        <NextIntlClientProvider
          locale={locale}
          messages={{ errors: ERRORS[locale] }}
          timeZone="UTC"
        >
          <CriticalErrorScreen error={error} reset={reset} />
        </NextIntlClientProvider>
      </body>
    </html>
  );
}

function CriticalErrorScreen({ error, reset }: Readonly<RootErrorBoundaryProps>) {
  const t = useTranslations("errors");
  const isDev = process.env.NODE_ENV === NodeEnv.DEVELOPMENT;

  return (
    <ErrorScreen
      testIdPrefix="global-error"
      status={t("critical.status")}
      title={t("critical.title")}
      description={t("critical.description")}
      icon={AlertTriangle}
      iconTone={IconTone.DESTRUCTIVE}
      mainRole="alert"
      withHeader={false}
      extras={
        <>
          {isDev && error?.message ? (
            <pre
              className="global-error__details bg-muted text-foreground border-border mb-4 max-h-40 overflow-auto rounded-md border p-3 text-left font-mono text-xs whitespace-pre-wrap sm:max-h-48 sm:p-4"
              data-testid="global-error__details"
            >
              {error.message}
            </pre>
          ) : null}

          {error?.digest ? (
            <div
              className="global-error__digest border-border bg-muted/40 flex flex-col items-center justify-center gap-2 rounded-md border p-3 sm:flex-row"
              data-testid="global-error__digest"
            >
              <span className="global-error__digest-label text-muted-foreground text-[11px] font-medium tracking-wider uppercase sm:text-xs">
                {t("errorId")}
              </span>
              <code
                className="global-error__digest-value text-foreground max-w-full font-mono text-[11px] break-all select-all sm:text-xs"
                data-testid="global-error__digest-value"
              >
                {error.digest}
              </code>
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
            title={t("critical.retryHint")}
            data-testid="global-error__retry"
            className={cn(ERROR_ACTION_BTN_CLASSES, "global-error__retry")}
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
