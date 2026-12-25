import { getTranslations } from "next-intl/server";
import type { Locale } from "@/context/shared/i18n/domain/Locale";
import type { RoadmapPhaseCopy } from "./roadmapCopy";

export async function phase3Words(locale: Locale): Promise<RoadmapPhaseCopy> {
  const t = await getTranslations({ locale, namespace: "roadmap" });
  return {
    label: t("phases.automation.label"),
    summary: t("phases.automation.summary"),
    modules: {
      "3.1": {
        name: t("modules.automation.name"),
        objective: t("modules.automation.objective"),
        userNeeds: [
          t("modules.automation.needs.repetitive"),
          t("modules.automation.needs.design"),
          t("modules.automation.needs.onItsOwn"),
        ],
        submodules: {
          triggers: { name: t("modules.automation.submodules.triggers.name") },
          rules: { name: t("modules.automation.submodules.rules.name") },
          workflows: { name: t("modules.automation.submodules.workflows.name") },
          actions: { name: t("modules.automation.submodules.actions.name") },
          compensation: { name: t("modules.automation.submodules.compensation.name") },
          builder: { name: t("modules.automation.submodules.builder.name") },
          generation: {
            name: t("modules.automation.submodules.generation.name"),
            note: t("modules.automation.submodules.generation.note"),
          },
          synchronisation: {
            name: t("modules.automation.submodules.synchronisation.name"),
            note: t("modules.automation.submodules.synchronisation.note"),
          },
          capture: { name: t("modules.automation.submodules.capture.name") },
          purchasing: {
            name: t("modules.automation.submodules.purchasing.name"),
            note: t("modules.automation.submodules.purchasing.note"),
          },
          autopilot: {
            name: t("modules.automation.submodules.autopilot.name"),
            note: t("modules.automation.submodules.autopilot.note"),
          },
        },
      },
      "3.2": {
        name: t("modules.notifications.name"),
        objective: t("modules.notifications.objective"),
        userNeeds: [
          t("modules.notifications.needs.immediate"),
          t("modules.notifications.needs.choose"),
          t("modules.notifications.needs.centre"),
        ],
        submodules: {
          centre: {
            name: t("modules.notifications.submodules.centre.name"),
            note: t("modules.notifications.submodules.centre.note"),
          },
          email: {
            name: t("modules.notifications.submodules.email.name"),
            note: t("modules.notifications.submodules.email.note"),
          },
          subscriptions: { name: t("modules.notifications.submodules.subscriptions.name") },
          preferences: { name: t("modules.notifications.submodules.preferences.name") },
          push: { name: t("modules.notifications.submodules.push.name") },
          realtime: {
            name: t("modules.notifications.submodules.realtime.name"),
            note: t("modules.notifications.submodules.realtime.note"),
          },
        },
      },
      "3.3": {
        name: t("modules.featureFlags.name"),
        objective: t("modules.featureFlags.objective"),
        userNeeds: [t("modules.featureFlags.needs.toggle"), t("modules.featureFlags.needs.trial")],
        submodules: {
          registry: { name: t("modules.featureFlags.submodules.registry.name") },
          tenant: { name: t("modules.featureFlags.submodules.tenant.name") },
          user: { name: t("modules.featureFlags.submodules.user.name") },
          rollout: { name: t("modules.featureFlags.submodules.rollout.name") },
          abTesting: { name: t("modules.featureFlags.submodules.abTesting.name") },
        },
      },
    },
  };
}
