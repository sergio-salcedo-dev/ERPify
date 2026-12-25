import { getTranslations } from "next-intl/server";
import type { Locale } from "@/context/shared/i18n/domain/Locale";
import type { RoadmapPhaseCopy } from "./roadmapCopy";

export async function phase6Words(locale: Locale): Promise<RoadmapPhaseCopy> {
  const t = await getTranslations({ locale, namespace: "roadmap" });
  return {
    label: t("phases.delivery.label"),
    summary: t("phases.delivery.summary"),
    modules: {
      "6.1": {
        name: t("modules.delivery.name"),
        objective: t("modules.delivery.objective"),
        userNeeds: [t("modules.delivery.needs.fast"), t("modules.delivery.needs.rollback")],
        submodules: {
          actions: {
            name: t("modules.delivery.submodules.actions.name"),
            note: t("modules.delivery.submodules.actions.note"),
          },
          promotion: { name: t("modules.delivery.submodules.promotion.name") },
          migrations: {
            name: t("modules.delivery.submodules.migrations.name"),
            note: t("modules.delivery.submodules.migrations.note"),
          },
          rollback: { name: t("modules.delivery.submodules.rollback.name") },
          artifacts: { name: t("modules.delivery.submodules.artifacts.name") },
        },
      },
      "6.2": {
        name: t("modules.quality.name"),
        objective: t("modules.quality.objective"),
        userNeeds: [t("modules.quality.needs.tested"), t("modules.quality.needs.regressions")],
        submodules: {
          behat: { name: t("modules.quality.submodules.behat.name") },
          contract: {
            name: t("modules.quality.submodules.contract.name"),
            note: t("modules.quality.submodules.contract.note"),
          },
          integration: { name: t("modules.quality.submodules.integration.name") },
          eventTesting: {
            name: t("modules.quality.submodules.eventTesting.name"),
            note: t("modules.quality.submodules.eventTesting.note"),
          },
          factories: {
            name: t("modules.quality.submodules.factories.name"),
            note: t("modules.quality.submodules.factories.note"),
          },
        },
      },
      "6.3": {
        name: t("modules.deployment.name"),
        objective: t("modules.deployment.objective"),
        userNeeds: [
          t("modules.deployment.needs.available"),
          t("modules.deployment.needs.performance"),
        ],
        submodules: {
          compose: { name: t("modules.deployment.submodules.compose.name") },
          iac: { name: t("modules.deployment.submodules.iac.name") },
          blueGreen: { name: t("modules.deployment.submodules.blueGreen.name") },
          workers: {
            name: t("modules.deployment.submodules.workers.name"),
            note: t("modules.deployment.submodules.workers.note"),
          },
        },
      },
      "6.4": {
        name: t("modules.assurance.name"),
        objective: t("modules.assurance.objective"),
        userNeeds: [
          t("modules.assurance.needs.vulnerabilities"),
          t("modules.assurance.needs.restore"),
        ],
        submodules: {
          dependencies: { name: t("modules.assurance.submodules.dependencies.name") },
          staticAnalysis: { name: t("modules.assurance.submodules.staticAnalysis.name") },
          gates: {
            name: t("modules.assurance.submodules.gates.name"),
            note: t("modules.assurance.submodules.gates.note"),
          },
          risks: {
            name: t("modules.assurance.submodules.risks.name"),
            note: t("modules.assurance.submodules.risks.note"),
          },
          backup: {
            name: t("modules.assurance.submodules.backup.name"),
            note: t("modules.assurance.submodules.backup.note"),
          },
          images: {
            name: t("modules.assurance.submodules.images.name"),
            note: t("modules.assurance.submodules.images.note"),
          },
        },
      },
    },
  };
}
