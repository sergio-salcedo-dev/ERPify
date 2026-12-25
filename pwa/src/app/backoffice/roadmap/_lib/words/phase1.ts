import { getTranslations } from "next-intl/server";
import type { Locale } from "@/context/shared/i18n/domain/Locale";
import type { RoadmapPhaseCopy } from "./roadmapCopy";

export async function phase1Words(locale: Locale): Promise<RoadmapPhaseCopy> {
  const t = await getTranslations({ locale, namespace: "roadmap" });
  return {
    label: t("phases.core.label"),
    summary: t("phases.core.summary"),
    modules: {
      "1.1": {
        name: t("modules.identity.name"),
        objective: t("modules.identity.objective"),
        userNeeds: [
          t("modules.identity.needs.manage"),
          t("modules.identity.needs.invite"),
          t("modules.identity.needs.profile"),
        ],
        submodules: {
          users: {
            name: t("modules.identity.submodules.users.name"),
            note: t("modules.identity.submodules.users.note"),
          },
          organizations: {
            name: t("modules.identity.submodules.organizations.name"),
            note: t("modules.identity.submodules.organizations.note"),
          },
          teams: { name: t("modules.identity.submodules.teams.name") },
          roles: {
            name: t("modules.identity.submodules.roles.name"),
            note: t("modules.identity.submodules.roles.note"),
          },
          profile: {
            name: t("modules.identity.submodules.profile.name"),
            note: t("modules.identity.submodules.profile.note"),
          },
        },
      },
      "1.2": {
        name: t("modules.commercial.name"),
        objective: t("modules.commercial.objective"),
        userNeeds: [
          t("modules.commercial.needs.singlePlace"),
          t("modules.commercial.needs.stages"),
          t("modules.commercial.needs.log"),
          t("modules.commercial.needs.followUp"),
          t("modules.commercial.needs.campaigns"),
        ],
        submodules: {
          leads: { name: t("modules.commercial.submodules.leads.name") },
          contacts: { name: t("modules.commercial.submodules.contacts.name") },
          pipeline: { name: t("modules.commercial.submodules.pipeline.name") },
          opportunities: { name: t("modules.commercial.submodules.opportunities.name") },
          campaigns: { name: t("modules.commercial.submodules.campaigns.name") },
          activities: { name: t("modules.commercial.submodules.activities.name") },
          notes: { name: t("modules.commercial.submodules.notes.name") },
          documents: {
            name: t("modules.commercial.submodules.documents.name"),
            note: t("modules.commercial.submodules.documents.note"),
          },
          scoring: { name: t("modules.commercial.submodules.scoring.name") },
          triggers: { name: t("modules.commercial.submodules.triggers.name") },
        },
      },
      "1.2b": {
        name: t("modules.tenders.name"),
        objective: t("modules.tenders.objective"),
        userNeeds: [
          t("modules.tenders.needs.deadline"),
          t("modules.tenders.needs.documentation"),
          t("modules.tenders.needs.decision"),
        ],
        submodules: {
          registry: { name: t("modules.tenders.submodules.registry.name") },
          deadlines: { name: t("modules.tenders.submodules.deadlines.name") },
          documents: { name: t("modules.tenders.submodules.documents.name") },
          decision: { name: t("modules.tenders.submodules.decision.name") },
          award: { name: t("modules.tenders.submodules.award.name") },
          kanban: { name: t("modules.tenders.submodules.kanban.name") },
        },
      },
      "1.2c": {
        name: t("modules.proposal.name"),
        objective: t("modules.proposal.objective"),
        userNeeds: [
          t("modules.proposal.needs.offer"),
          t("modules.proposal.needs.validity"),
          t("modules.proposal.needs.site"),
        ],
        submodules: {
          documents: { name: t("modules.proposal.submodules.documents.name") },
          estimate: { name: t("modules.proposal.submodules.estimate.name") },
          lifecycle: { name: t("modules.proposal.submodules.lifecycle.name") },
          accept: {
            name: t("modules.proposal.submodules.accept.name"),
            note: t("modules.proposal.submodules.accept.note"),
          },
        },
      },
      "1.3": {
        name: t("modules.projects.name"),
        objective: t("modules.projects.objective"),
        userNeeds: [
          t("modules.projects.needs.control"),
          t("modules.projects.needs.progress"),
          t("modules.projects.needs.who"),
        ],
        submodules: {
          projects: { name: t("modules.projects.submodules.projects.name") },
          phases: { name: t("modules.projects.submodules.phases.name") },
          chapters: { name: t("modules.projects.submodules.chapters.name") },
          tasks: { name: t("modules.projects.submodules.tasks.name") },
          planning: { name: t("modules.projects.submodules.planning.name") },
          progress: { name: t("modules.projects.submodules.progress.name") },
          status: { name: t("modules.projects.submodules.status.name") },
          resources: { name: t("modules.projects.submodules.resources.name") },
        },
      },
      "1.3b": {
        name: t("modules.siteOperations.name"),
        objective: t("modules.siteOperations.objective"),
        userNeeds: [
          t("modules.siteOperations.needs.diary"),
          t("modules.siteOperations.needs.certify"),
          t("modules.siteOperations.needs.records"),
        ],
        submodules: {
          diary: { name: t("modules.siteOperations.submodules.diary.name") },
          measurements: { name: t("modules.siteOperations.submodules.measurements.name") },
          certifications: {
            name: t("modules.siteOperations.submodules.certifications.name"),
            note: t("modules.siteOperations.submodules.certifications.note"),
          },
          incidents: { name: t("modules.siteOperations.submodules.incidents.name") },
          quality: { name: t("modules.siteOperations.submodules.quality.name") },
          safety: { name: t("modules.siteOperations.submodules.safety.name") },
          planning: { name: t("modules.siteOperations.submodules.planning.name") },
        },
      },
      "1.4": {
        name: t("modules.budgeting.name"),
        objective: t("modules.budgeting.objective"),
        userNeeds: [
          t("modules.budgeting.needs.lines"),
          t("modules.budgeting.needs.templates"),
          t("modules.budgeting.needs.margin"),
          t("modules.budgeting.needs.tender"),
        ],
        submodules: {
          creation: { name: t("modules.budgeting.submodules.creation.name") },
          lines: { name: t("modules.budgeting.submodules.lines.name") },
          templates: { name: t("modules.budgeting.submodules.templates.name") },
          versions: { name: t("modules.budgeting.submodules.versions.name") },
          margin: { name: t("modules.budgeting.submodules.margin.name") },
          forecast: { name: t("modules.budgeting.submodules.forecast.name") },
          preBid: {
            name: t("modules.budgeting.submodules.preBid.name"),
            note: t("modules.budgeting.submodules.preBid.note"),
          },
        },
      },
      "1.5": {
        name: t("modules.procurement.name"),
        objective: t("modules.procurement.objective"),
        userNeeds: [
          t("modules.procurement.needs.where"),
          t("modules.procurement.needs.orders"),
          t("modules.procurement.needs.reserve"),
          t("modules.procurement.needs.lowStock"),
        ],
        submodules: {
          suppliers: { name: t("modules.procurement.submodules.suppliers.name") },
          orders: { name: t("modules.procurement.submodules.orders.name") },
          materials: { name: t("modules.procurement.submodules.materials.name") },
          locations: { name: t("modules.procurement.submodules.locations.name") },
          movements: { name: t("modules.procurement.submodules.movements.name") },
          reservations: { name: t("modules.procurement.submodules.reservations.name") },
          reorder: { name: t("modules.procurement.submodules.reorder.name") },
        },
      },
      "1.6": {
        name: t("modules.configurator.name"),
        objective: t("modules.configurator.objective"),
        userNeeds: [
          t("modules.configurator.needs.layers"),
          t("modules.configurator.needs.reuse"),
          t("modules.configurator.needs.budget"),
        ],
        submodules: {
          layers: { name: t("modules.configurator.submodules.layers.name") },
          components: { name: t("modules.configurator.submodules.components.name") },
          cost: { name: t("modules.configurator.submodules.cost.name") },
          productivity: { name: t("modules.configurator.submodules.productivity.name") },
          pricing: { name: t("modules.configurator.submodules.pricing.name") },
          output: {
            name: t("modules.configurator.submodules.output.name"),
            note: t("modules.configurator.submodules.output.note"),
          },
        },
      },
    },
  };
}
