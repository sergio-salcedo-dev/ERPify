import { getTranslations } from "next-intl/server";
import type { Locale } from "@/context/shared/i18n/domain/Locale";
import type { RoadmapPhaseCopy } from "./roadmapCopy";

export async function phase5Words(locale: Locale): Promise<RoadmapPhaseCopy> {
  const t = await getTranslations({ locale, namespace: "roadmap" });
  return {
    label: t("phases.integration.label"),
    summary: t("phases.integration.summary"),
    modules: {
      "5.1": {
        name: t("modules.integration.name"),
        objective: t("modules.integration.objective"),
        userNeeds: [
          t("modules.integration.needs.connect"),
          t("modules.integration.needs.transfer"),
          t("modules.integration.needs.events"),
        ],
        submodules: {
          webhooks: { name: t("modules.integration.submodules.webhooks.name") },
          gateway: { name: t("modules.integration.submodules.gateway.name") },
          connectors: { name: t("modules.integration.submodules.connectors.name") },
          pipelines: { name: t("modules.integration.submodules.pipelines.name") },
          eventBus: { name: t("modules.integration.submodules.eventBus.name") },
        },
      },
      "5.2": {
        name: t("modules.extensions.name"),
        objective: t("modules.extensions.objective"),
        userNeeds: [t("modules.extensions.needs.modules"), t("modules.extensions.needs.pay")],
        submodules: {
          registry: { name: t("modules.extensions.submodules.registry.name") },
          toggle: { name: t("modules.extensions.submodules.toggle.name") },
          hooks: { name: t("modules.extensions.submodules.hooks.name") },
          api: { name: t("modules.extensions.submodules.api.name") },
        },
      },
    },
  };
}
