"use client";

import { useCallback, useEffect, useRef, useState } from "react";
import { useTranslations } from "next-intl";
import { RefreshCw } from "lucide-react";
import { container } from "@/context/shared/dependency-injection/infrastructure/Container";
import type { HealthCheck } from "@/context/backoffice/health/domain/HealthCheck";
import type { ProblemDetails } from "@/context/shared/error/domain/ProblemDetails";
import { problemOf } from "@/context/shared/error/infrastructure/problemOf";
import { HttpError } from "@/context/shared/http-client/domain/HttpError";
import { apiScope } from "@/context/shared/observability/domain/TelemetryScope";
import { telemetry } from "@/context/shared/observability/infrastructure";
import {
  aggregateSystemStatus,
  deriveSystemStatus,
} from "@/context/shared/system-status/domain/SystemStatus";
import { useSystemStatusWords } from "@/context/shared/system-status/infrastructure/ui/useSystemStatusWords";
import { Button } from "@/components/ui/button";
import { ProblemDisplay } from "@/components/erpify";
import { SystemStatusBanner } from "./_components/SystemStatusBanner";
import { HealthComponentRow } from "./_components/HealthComponentRow";

/** Structural view of any back-office health use case (API or database). */
interface HealthUseCase {
  run(): Promise<HealthCheck>;
}

interface MonitoredComponent {
  key: "backoffice" | "database";
  useCase: string;
  scope: string;
}

const MONITORED_COMPONENTS: readonly MonitoredComponent[] = [
  {
    key: "backoffice",
    useCase: "BackOfficeCheckHealth",
    scope: "backoffice-health",
  },
  {
    key: "database",
    useCase: "BackOfficeCheckDatabaseHealth",
    scope: "backoffice-database-health",
  },
];

interface ComponentCheck {
  result: HealthCheck | null;
  problem: ProblemDetails | null;
}

const PENDING: ComponentCheck = { result: null, problem: null };

async function runComponentCheck(useCase: string, scope: string): Promise<ComponentCheck> {
  try {
    const result = await container.get<HealthUseCase>(useCase).run();
    return { result, problem: null };
  } catch (err) {
    // An error that is not an answer is reported by problemOf.
    if (err instanceof HttpError) {
      telemetry.warn("BackOffice health check failed", { scope: apiScope(scope), cause: err });
    }
    return { result: null, problem: problemOf(err) };
  }
}

export default function HealthPage() {
  const t = useTranslations("systemStatus");
  const routes = useTranslations("routes");
  const words = useSystemStatusWords();
  const names: Record<MonitoredComponent["key"], string> = {
    backoffice: t("component.backoffice"),
    database: t("component.database"),
  };
  const [checks, setChecks] = useState<Record<string, ComponentCheck>>({});
  const [checking, setChecking] = useState(true);
  const mountedRef = useRef(true);

  const runCheck = useCallback(async () => {
    setChecking(true);
    const settled = await Promise.all(
      MONITORED_COMPONENTS.map(async (component) => {
        const check = await runComponentCheck(component.useCase, component.scope);
        return [component.key, check] as const;
      }),
    );
    if (!mountedRef.current) return;
    setChecks(Object.fromEntries(settled));
    setChecking(false);
  }, []);

  useEffect(() => {
    mountedRef.current = true;
    // eslint-disable-next-line react-hooks/set-state-in-effect
    runCheck();
    return () => {
      mountedRef.current = false;
    };
  }, [runCheck]);

  const componentViews = MONITORED_COMPONENTS.map((component) => {
    const check = checks[component.key] ?? PENDING;
    const view = deriveSystemStatus({
      checking,
      failed: check.problem !== null,
      result: check.result,
    });
    return { component, check, view };
  });

  // The banner announces the worst status only, so a component that moves under it changes a row
  // and nothing else. Read the roll call out with it, in the banner's own region.
  const rollCall = words.rollCall(
    componentViews.map(({ component, view }) => ({
      name: names[component.key],
      status: view.status,
    })),
  );

  const bannerView = checking
    ? {
        status: deriveSystemStatus({ checking, failed: false, result: null }).status,
        datetime: null,
      }
    : aggregateSystemStatus(componentViews.map(({ view }) => view));

  return (
    <div className="health-page space-y-8">
      <header className="health-page__header flex flex-col gap-1">
        <h1 className="text-foreground text-2xl font-semibold tracking-tight">
          {routes("health")}
        </h1>
        <p className="text-muted-foreground text-sm">{t("health.subtitle")}</p>
      </header>

      <section className="health-page__status bg-card border-border space-y-6 rounded-lg border p-6">
        <SystemStatusBanner
          status={bannerView.status}
          datetime={bannerView.datetime}
          detail={rollCall}
          testId="backoffice-health__banner"
        />

        <div className="health-page__components">
          <h2 className="text-muted-foreground mb-2 text-xs font-semibold tracking-wide uppercase">
            {t("components")}
          </h2>
          {componentViews.map(({ component, view }) => (
            <HealthComponentRow
              key={component.key}
              name={names[component.key]}
              status={view.status}
              testId={`backoffice-health__component-${component.key}`}
            />
          ))}
        </div>

        {componentViews.map(({ component, check }) =>
          check.problem ? (
            <div
              key={component.key}
              className="health-page__problem space-y-2"
              data-testid={`backoffice-health__problem-${component.key}`}
            >
              <h3 className="text-foreground text-sm font-medium">{names[component.key]}</h3>
              <ProblemDisplay variant="inline" problem={check.problem} />
            </div>
          ) : null,
        )}

        <div className="health-page__actions flex justify-end">
          <Button
            variant="ghost"
            onClick={() => {
              if (!checking) void runCheck();
            }}
            // Not `disabled`, which would drop the focus of whoever pressed it.
            aria-disabled={checking || undefined}
            className="aria-disabled:opacity-50"
            title={t("refreshHint")}
            data-testid="backoffice-health__refresh"
          >
            <RefreshCw className={`size-4 ${checking ? "animate-spin" : ""}`} aria-hidden="true" />
            {checking ? t("status.checking") : t("refresh")}
          </Button>
        </div>
      </section>
    </div>
  );
}
