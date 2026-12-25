import { getTranslations } from "next-intl/server";
import type { ContextArea, DomainContext } from "./domainModel";

export interface DomainContextWords {
  /** Only for the group the model does not name. */
  name?: string;
  responsibility: string;
  /** What each term of the context means, by the term. */
  definitions: Readonly<Partial<Record<string, string>>>;
}

export interface DomainWords {
  areas: Record<ContextArea, string>;
  personas: ReadonlyArray<{ name: string; focus: string }>;
  /** Throws for a context nobody described, rather than drawing an empty card. */
  context(context: Pick<DomainContext, "key">): DomainContextWords;
}

/** What the page says about the people ERPify serves and about each context, in the reader's language. */
export async function domainWords(): Promise<DomainWords> {
  const t = await getTranslations("about");
  const contexts: Readonly<Partial<Record<string, DomainContextWords>>> = {
    commercial: {
      responsibility: t("contexts.commercial.responsibility"),
      definitions: {
        Lead: t("contexts.commercial.terms.lead"),
        Opportunity: t("contexts.commercial.terms.opportunity"),
        Campaign: t("contexts.commercial.terms.campaign"),
        Account: t("contexts.commercial.terms.account"),
      },
    },
    tender: {
      responsibility: t("contexts.tender.responsibility"),
      definitions: {
        PublicTender: t("contexts.tender.terms.publicTender"),
        BidDecision: t("contexts.tender.terms.bidDecision"),
        AwardStatus: t("contexts.tender.terms.awardStatus"),
      },
    },
    proposal: {
      responsibility: t("contexts.proposal.responsibility"),
      definitions: {
        Proposal: t("contexts.proposal.terms.proposal"),
        ValidityPeriod: t("contexts.proposal.terms.validityPeriod"),
        CostEstimate: t("contexts.proposal.terms.costEstimate"),
      },
    },
    operations: {
      responsibility: t("contexts.operations.responsibility"),
      definitions: {
        Project: t("contexts.operations.terms.project"),
        Phase: t("contexts.operations.terms.phase"),
        ProgressEntry: t("contexts.operations.terms.progressEntry"),
      },
    },
    "site-operations": {
      responsibility: t("contexts.siteOperations.responsibility"),
      definitions: {
        Certification: t("contexts.siteOperations.terms.certification"),
        Measurement: t("contexts.siteOperations.terms.measurement"),
        SiteDiary: t("contexts.siteOperations.terms.siteDiary"),
        SafetyRecord: t("contexts.siteOperations.terms.safetyRecord"),
      },
    },
    "operations-budgeting": {
      responsibility: t("contexts.operationsBudgeting.responsibility"),
      definitions: {
        Budget: t("contexts.operationsBudgeting.terms.budget"),
        Configuration: t("contexts.operationsBudgeting.terms.configuration"),
        PreBidStudy: t("contexts.operationsBudgeting.terms.preBidStudy"),
      },
    },
    "operations-procurement": {
      responsibility: t("contexts.operationsProcurement.responsibility"),
      definitions: {
        PurchaseOrder: t("contexts.operationsProcurement.terms.purchaseOrder"),
        StockMovement: t("contexts.operationsProcurement.terms.stockMovement"),
        Reservation: t("contexts.operationsProcurement.terms.reservation"),
      },
    },
    resources: {
      responsibility: t("contexts.resources.responsibility"),
      definitions: {
        Machine: t("contexts.resources.terms.machine"),
        Assignment: t("contexts.resources.terms.assignment"),
        InternalRate: t("contexts.resources.terms.internalRate"),
      },
    },
    "operations-workforce": {
      responsibility: t("contexts.operationsWorkforce.responsibility"),
      definitions: {
        WorkLog: t("contexts.operationsWorkforce.terms.workLog"),
        LaborRate: t("contexts.operationsWorkforce.terms.laborRate"),
      },
    },
    backoffice: {
      responsibility: t("contexts.backoffice.responsibility"),
      definitions: {
        Invoice: t("contexts.backoffice.terms.invoice"),
        Payment: t("contexts.backoffice.terms.payment"),
        CostEntry: t("contexts.backoffice.terms.costEntry"),
      },
    },
    "cost-allocation": {
      responsibility: t("contexts.costAllocation.responsibility"),
      definitions: {
        CostCenter: t("contexts.costAllocation.terms.costCenter"),
        AllocationRule: t("contexts.costAllocation.terms.allocationRule"),
      },
    },
    commissions: {
      responsibility: t("contexts.commissions.responsibility"),
      definitions: {
        CommissionPlan: t("contexts.commissions.terms.commissionPlan"),
        CommissionAccrual: t("contexts.commissions.terms.commissionAccrual"),
      },
    },
    organization: {
      responsibility: t("contexts.organization.responsibility"),
      definitions: {
        Organization: t("contexts.organization.terms.organization"),
        Party: t("contexts.organization.terms.party"),
        PartyRole: t("contexts.organization.terms.partyRole"),
      },
    },
    portals: {
      responsibility: t("contexts.portals.responsibility"),
      definitions: {
        PortalAccess: t("contexts.portals.terms.portalAccess"),
        AccessScope: t("contexts.portals.terms.accessScope"),
      },
    },
    shared: {
      name: t("contexts.shared.name"),
      responsibility: t("contexts.shared.responsibility"),
      definitions: {
        FeatureFlag: t("contexts.shared.terms.featureFlag"),
        AutomationRule: t("contexts.shared.terms.automationRule"),
        Notification: t("contexts.shared.terms.notification"),
      },
    },
  };

  return {
    areas: {
      commercial: t("areas.commercial"),
      site: t("areas.site"),
      operations: t("areas.operations"),
      finance: t("areas.finance"),
      platform: t("areas.platform"),
    },
    personas: [
      { name: t("personas.engineer.name"), focus: t("personas.engineer.focus") },
      { name: t("personas.sales.name"), focus: t("personas.sales.focus") },
      { name: t("personas.finance.name"), focus: t("personas.finance.focus") },
      { name: t("personas.developer.name"), focus: t("personas.developer.focus") },
    ],
    context({ key }) {
      const words = contexts[key];
      if (words === undefined) throw new Error(`No words for the bounded context ${key}.`);
      return words;
    },
  };
}

/** What a term of a context means, which the context's words have to hold. */
export function definitionOf(words: DomainContextWords, term: string): string {
  const definition = words.definitions[term];
  if (definition === undefined) throw new Error(`No definition for the term ${term}.`);
  return definition;
}
