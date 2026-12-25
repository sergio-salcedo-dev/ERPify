import { getTranslations } from "next-intl/server";
import type { Locale } from "@/context/shared/i18n/domain/Locale";
import type { RoadmapPhaseCopy } from "./roadmapCopy";

export async function phase4Words(locale: Locale): Promise<RoadmapPhaseCopy> {
  const t = await getTranslations({ locale, namespace: "roadmap" });
  return {
    label: t("phases.analytics.label"),
    summary: t("phases.analytics.summary"),
    modules: {
      "4.1": {
        name: t("modules.reporting.name"),
        objective: t("modules.reporting.objective"),
        userNeeds: [
          t("modules.reporting.needs.dashboards"),
          t("modules.reporting.needs.kpis"),
          t("modules.reporting.needs.share"),
        ],
        submodules: {
          kpis: { name: t("modules.reporting.submodules.kpis.name") },
          projectDashboards: { name: t("modules.reporting.submodules.projectDashboards.name") },
          financialDashboards: { name: t("modules.reporting.submodules.financialDashboards.name") },
          export: { name: t("modules.reporting.submodules.export.name") },
          aggregation: { name: t("modules.reporting.submodules.aggregation.name") },
        },
      },
      "4.2": {
        name: t("modules.analytics.name"),
        objective: t("modules.analytics.objective"),
        userNeeds: [
          t("modules.analytics.needs.variance"),
          t("modules.analytics.needs.profitable"),
          t("modules.analytics.needs.bottlenecks"),
        ],
        submodules: {
          deviation: { name: t("modules.analytics.submodules.deviation.name") },
          profitability: { name: t("modules.analytics.submodules.profitability.name") },
          forecasting: { name: t("modules.analytics.submodules.forecasting.name") },
          prediction: { name: t("modules.analytics.submodules.prediction.name") },
          bottlenecks: { name: t("modules.analytics.submodules.bottlenecks.name") },
        },
      },
    },
  };
}
