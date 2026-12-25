import { getTranslations } from "next-intl/server";
import type { Locale } from "@/context/shared/i18n/domain/Locale";
import type { RoadmapModule } from "./roadmap";

export interface RoadmapModuleWords {
  name: string;
  userNeeds: readonly string[];
}

/**
 * How to name a roadmap module and the needs it covers, in one language.
 *
 * The caller states the language because two pages show the same module and speak differently: a planned
 * module's page follows the reader, the roadmap page is written in English. A module the catalogue does not
 * hold is answered with the English words beside its data, so only the English page may show one.
 */
export async function roadmapWords(
  locale: Locale,
): Promise<(module: RoadmapModule) => RoadmapModuleWords> {
  const t = await getTranslations({ locale, namespace: "roadmap" });
  const held: Readonly<Partial<Record<string, RoadmapModuleWords>>> = {
    "1.1": {
      name: t("modules.identity.name"),
      userNeeds: [
        t("modules.identity.needs.manage"),
        t("modules.identity.needs.invite"),
        t("modules.identity.needs.profile"),
      ],
    },
    "1.2": {
      name: t("modules.commercial.name"),
      userNeeds: [
        t("modules.commercial.needs.singlePlace"),
        t("modules.commercial.needs.stages"),
        t("modules.commercial.needs.log"),
        t("modules.commercial.needs.followUp"),
        t("modules.commercial.needs.campaigns"),
      ],
    },
    "1.2c": {
      name: t("modules.proposal.name"),
      userNeeds: [
        t("modules.proposal.needs.offer"),
        t("modules.proposal.needs.validity"),
        t("modules.proposal.needs.site"),
      ],
    },
    "1.3": {
      name: t("modules.projects.name"),
      userNeeds: [
        t("modules.projects.needs.control"),
        t("modules.projects.needs.progress"),
        t("modules.projects.needs.who"),
      ],
    },
    "1.4": {
      name: t("modules.budgeting.name"),
      userNeeds: [
        t("modules.budgeting.needs.lines"),
        t("modules.budgeting.needs.templates"),
        t("modules.budgeting.needs.margin"),
        t("modules.budgeting.needs.tender"),
      ],
    },
    "1.5": {
      name: t("modules.procurement.name"),
      userNeeds: [
        t("modules.procurement.needs.where"),
        t("modules.procurement.needs.orders"),
        t("modules.procurement.needs.reserve"),
        t("modules.procurement.needs.lowStock"),
      ],
    },
    "1.6": {
      name: t("modules.configurator.name"),
      userNeeds: [
        t("modules.configurator.needs.layers"),
        t("modules.configurator.needs.reuse"),
        t("modules.configurator.needs.budget"),
      ],
    },
    "2.1": {
      name: t("modules.workforce.name"),
      userNeeds: [
        t("modules.workforce.needs.hours"),
        t("modules.workforce.needs.logs"),
        t("modules.workforce.needs.cost"),
        t("modules.workforce.needs.workload"),
      ],
    },
    "2.3": {
      name: t("modules.finance.name"),
      userNeeds: [
        t("modules.finance.needs.invoices"),
        t("modules.finance.needs.outstanding"),
        t("modules.finance.needs.treasury"),
        t("modules.finance.needs.margin"),
      ],
    },
    "2.5": {
      name: t("modules.costAllocation.name"),
      userNeeds: [
        t("modules.costAllocation.needs.centres"),
        t("modules.costAllocation.needs.charge"),
        t("modules.costAllocation.needs.audit"),
      ],
    },
    "2.6": {
      name: t("modules.portals.name"),
      userNeeds: [
        t("modules.portals.needs.client"),
        t("modules.portals.needs.supplier"),
        t("modules.portals.needs.employee"),
      ],
    },
    "2.7": {
      name: t("modules.commissions.name"),
      userNeeds: [
        t("modules.commissions.needs.define"),
        t("modules.commissions.needs.computed"),
        t("modules.commissions.needs.settle"),
      ],
    },
    "3.2": {
      name: t("modules.notifications.name"),
      userNeeds: [
        t("modules.notifications.needs.immediate"),
        t("modules.notifications.needs.choose"),
        t("modules.notifications.needs.centre"),
      ],
    },
    "3.3": {
      name: t("modules.featureFlags.name"),
      userNeeds: [t("modules.featureFlags.needs.toggle"), t("modules.featureFlags.needs.trial")],
    },
    "4.2": {
      name: t("modules.analytics.name"),
      userNeeds: [
        t("modules.analytics.needs.variance"),
        t("modules.analytics.needs.profitable"),
        t("modules.analytics.needs.bottlenecks"),
      ],
    },
  };

  return (module) => {
    if (module.name !== undefined) return { name: module.name, userNeeds: module.userNeeds };
    const words = held[module.code];
    if (words === undefined) throw new Error(`No words for the roadmap module ${module.code}.`);
    return words;
  };
}
