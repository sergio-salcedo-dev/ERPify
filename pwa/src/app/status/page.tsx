"use client";

import { useCallback, useEffect, useState } from "react";
import { useRouter } from "next/navigation";
import { useTranslations } from "next-intl";
import { RefreshCw } from "lucide-react";
import { container } from "@/context/shared/dependency-injection/infrastructure/Container";
import { CheckHealth } from "@/context/frontoffice/health/application/CheckHealth";
import type { HealthCheck } from "@/context/frontoffice/health/domain/HealthCheck";
import { Routes } from "@/context/shared/routing/domain/Routes";
import { safeHref } from "@/context/shared/navigation/domain/safeHref";
import { apiScope } from "@/context/shared/observability/domain/TelemetryScope";
import { telemetry } from "@/context/shared/observability/infrastructure";
import { Navbar } from "@/app/_components/Navbar";
import { Footer } from "@/app/_components/Footer";
import { Button } from "@/components/ui/button";
import { StatusBanner } from "./_components/StatusBanner";
import { ComponentStatusRow } from "./_components/ComponentStatusRow";
import { deriveSystemStatus } from "@/context/shared/system-status/domain/SystemStatus";

export default function StatusPage() {
  const router = useRouter();
  const t = useTranslations("systemStatus");
  const routes = useTranslations("routes");
  const [result, setResult] = useState<HealthCheck | null>(null);
  const [checking, setChecking] = useState(true);
  const [failed, setFailed] = useState(false);

  const runCheck = useCallback(async () => {
    setChecking(true);
    setFailed(false);
    try {
      const useCase = container.get<CheckHealth>("FrontOfficeCheckHealth");
      setResult(await useCase.run());
    } catch (err) {
      // Ops-only diagnostics (silent in prod via the telemetry port); the
      // anonymous user only ever sees the generic DISRUPTED banner.
      telemetry.warn("FrontOffice health check failed", {
        scope: apiScope("frontoffice-health"),
        cause: err,
      });
      setResult(null);
      setFailed(true);
    } finally {
      setChecking(false);
    }
  }, []);

  useEffect(() => {
    // runCheck resets checking/failed before its first await; that initial
    // setState is intentional (it also drives the manual Retry path) and runs
    // through a stable callback, so the cascading-render warning does not apply.
    // eslint-disable-next-line react-hooks/set-state-in-effect
    runCheck();
  }, [runCheck]);

  const view = deriveSystemStatus({ checking, failed, result });

  return (
    <div className="status-page flex min-h-screen flex-col bg-background font-sans">
      <Navbar goToBackoffice={() => router.push(safeHref(Routes.BACKOFFICE))} />

      <main className="status-page__main flex-grow">
        <section className="status-page__content mx-auto max-w-3xl px-4 py-12 sm:px-6 md:py-20 lg:px-8">
          <header className="status-page__header mb-8 text-center">
            <h1 className="status-page__title text-3xl font-extrabold tracking-tight text-foreground md:text-4xl">
              {routes("status")}
            </h1>
            <p className="status-page__subtitle mt-3 text-muted-foreground">
              {t("service.subtitle")}
            </p>
          </header>

          <StatusBanner
            status={view.status}
            datetime={view.datetime}
            testId="status-page__banner"
          />

          <div className="status-page__components mt-8 rounded-2xl border border-border bg-card p-6 shadow-sm">
            <h2 className="status-page__components-title mb-2 text-sm font-semibold tracking-wide text-muted-foreground uppercase">
              {t("components")}
            </h2>
            <ComponentStatusRow
              name={t("component.frontoffice")}
              status={view.status}
              testId="status-page__component-frontoffice"
            />
          </div>

          <div className="status-page__actions mt-6 flex justify-center">
            <Button
              variant="ghost"
              size="lg"
              onClick={() => {
                if (!checking) runCheck();
              }}
              // Not `disabled`, which would drop the focus of whoever has just pressed it.
              aria-disabled={checking}
              title={t("refreshHint")}
              aria-label={checking ? undefined : t("refreshStatus")}
              data-testid="status-page__refresh"
              className="status-page__refresh aria-disabled:opacity-50"
            >
              <RefreshCw
                className={`size-4 ${checking ? "animate-spin" : ""}`}
                aria-hidden="true"
              />
              {checking ? t("status.checking") : t("refresh")}
            </Button>
          </div>
        </section>
      </main>

      <Footer />
    </div>
  );
}
