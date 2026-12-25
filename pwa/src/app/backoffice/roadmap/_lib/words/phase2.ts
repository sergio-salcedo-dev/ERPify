import { getTranslations } from "next-intl/server";
import type { Locale } from "@/context/shared/i18n/domain/Locale";
import type { RoadmapPhaseCopy } from "./roadmapCopy";

export async function phase2Words(locale: Locale): Promise<RoadmapPhaseCopy> {
  const t = await getTranslations({ locale, namespace: "roadmap" });
  return {
    label: t("phases.operations.label"),
    summary: t("phases.operations.summary"),
    modules: {
      "2.1": {
        name: t("modules.workforce.name"),
        objective: t("modules.workforce.objective"),
        userNeeds: [
          t("modules.workforce.needs.hours"),
          t("modules.workforce.needs.logs"),
          t("modules.workforce.needs.cost"),
          t("modules.workforce.needs.workload"),
        ],
        submodules: {
          employees: { name: t("modules.workforce.submodules.employees.name") },
          subcontractors: { name: t("modules.workforce.submodules.subcontractors.name") },
          logs: { name: t("modules.workforce.submodules.logs.name") },
          time: { name: t("modules.workforce.submodules.time.name") },
          scheduling: { name: t("modules.workforce.submodules.scheduling.name") },
          cost: { name: t("modules.workforce.submodules.cost.name") },
        },
      },
      "2.2": {
        name: t("modules.documents.name"),
        objective: t("modules.documents.objective"),
        userNeeds: [
          t("modules.documents.needs.together"),
          t("modules.documents.needs.latest"),
          t("modules.documents.needs.control"),
        ],
        submodules: {
          linked: { name: t("modules.documents.submodules.linked.name") },
          templates: { name: t("modules.documents.submodules.templates.name") },
          permissions: { name: t("modules.documents.submodules.permissions.name") },
          signatures: { name: t("modules.documents.submodules.signatures.name") },
          licences: { name: t("modules.documents.submodules.licences.name") },
          audit: {
            name: t("modules.documents.submodules.audit.name"),
            note: t("modules.documents.submodules.audit.note"),
          },
        },
      },
      "2.3": {
        name: t("modules.finance.name"),
        objective: t("modules.finance.objective"),
        userNeeds: [
          t("modules.finance.needs.invoices"),
          t("modules.finance.needs.outstanding"),
          t("modules.finance.needs.treasury"),
          t("modules.finance.needs.margin"),
        ],
        submodules: {
          banks: {
            name: t("modules.finance.submodules.banks.name"),
            note: t("modules.finance.submodules.banks.note"),
          },
          invoices: { name: t("modules.finance.submodules.invoices.name") },
          payments: { name: t("modules.finance.submodules.payments.name") },
          certifications: {
            name: t("modules.finance.submodules.certifications.name"),
            note: t("modules.finance.submodules.certifications.note"),
          },
          reconciliation: { name: t("modules.finance.submodules.reconciliation.name") },
          journal: { name: t("modules.finance.submodules.journal.name") },
          cashFlow: { name: t("modules.finance.submodules.cashFlow.name") },
          costs: { name: t("modules.finance.submodules.costs.name") },
          tax: { name: t("modules.finance.submodules.tax.name") },
          reporting: { name: t("modules.finance.submodules.reporting.name") },
        },
      },
      "2.4": {
        name: t("modules.mobile.name"),
        objective: t("modules.mobile.objective"),
        userNeeds: [
          t("modules.mobile.needs.logs"),
          t("modules.mobile.needs.photos"),
          t("modules.mobile.needs.sync"),
        ],
        submodules: {
          logs: { name: t("modules.mobile.submodules.logs.name") },
          photos: { name: t("modules.mobile.submodules.photos.name") },
          offline: { name: t("modules.mobile.submodules.offline.name") },
          approvals: { name: t("modules.mobile.submodules.approvals.name") },
          measurements: {
            name: t("modules.mobile.submodules.measurements.name"),
            note: t("modules.mobile.submodules.measurements.note"),
          },
        },
      },
      "2.5": {
        name: t("modules.costAllocation.name"),
        objective: t("modules.costAllocation.objective"),
        userNeeds: [
          t("modules.costAllocation.needs.centres"),
          t("modules.costAllocation.needs.charge"),
          t("modules.costAllocation.needs.audit"),
        ],
        submodules: {
          centres: { name: t("modules.costAllocation.submodules.centres.name") },
          drivers: {
            name: t("modules.costAllocation.submodules.drivers.name"),
            note: t("modules.costAllocation.submodules.drivers.note"),
          },
          rules: {
            name: t("modules.costAllocation.submodules.rules.name"),
            note: t("modules.costAllocation.submodules.rules.note"),
          },
          runs: { name: t("modules.costAllocation.submodules.runs.name") },
          overhead: { name: t("modules.costAllocation.submodules.overhead.name") },
          trail: { name: t("modules.costAllocation.submodules.trail.name") },
        },
      },
      "2.6": {
        name: t("modules.portals.name"),
        objective: t("modules.portals.objective"),
        userNeeds: [
          t("modules.portals.needs.client"),
          t("modules.portals.needs.supplier"),
          t("modules.portals.needs.employee"),
        ],
        submodules: {
          shell: {
            name: t("modules.portals.submodules.shell.name"),
            note: t("modules.portals.submodules.shell.note"),
          },
          client: { name: t("modules.portals.submodules.client.name") },
          supplier: { name: t("modules.portals.submodules.supplier.name") },
          subcontractor: { name: t("modules.portals.submodules.subcontractor.name") },
          employee: { name: t("modules.portals.submodules.employee.name") },
          invitations: { name: t("modules.portals.submodules.invitations.name") },
        },
      },
      "2.7": {
        name: t("modules.commissions.name"),
        objective: t("modules.commissions.objective"),
        userNeeds: [
          t("modules.commissions.needs.define"),
          t("modules.commissions.needs.computed"),
          t("modules.commissions.needs.settle"),
        ],
        submodules: {
          plans: {
            name: t("modules.commissions.submodules.plans.name"),
            note: t("modules.commissions.submodules.plans.note"),
          },
          beneficiaries: { name: t("modules.commissions.submodules.beneficiaries.name") },
          triggers: {
            name: t("modules.commissions.submodules.triggers.name"),
            note: t("modules.commissions.submodules.triggers.note"),
          },
          accrual: { name: t("modules.commissions.submodules.accrual.name") },
          statements: { name: t("modules.commissions.submodules.statements.name") },
        },
      },
      "2.8": {
        name: t("modules.resources.name"),
        objective: t("modules.resources.objective"),
        userNeeds: [
          t("modules.resources.needs.inventory"),
          t("modules.resources.needs.assign"),
          t("modules.resources.needs.maintenance"),
        ],
        submodules: {
          machinery: { name: t("modules.resources.submodules.machinery.name") },
          vehicles: { name: t("modules.resources.submodules.vehicles.name") },
          assignments: { name: t("modules.resources.submodules.assignments.name") },
          rate: { name: t("modules.resources.submodules.rate.name") },
          maintenance: { name: t("modules.resources.submodules.maintenance.name") },
        },
      },
    },
  };
}
