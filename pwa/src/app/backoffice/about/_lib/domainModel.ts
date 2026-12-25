/**
 * The domain model the "About ERPify" page ({@link AboutPage} at `/backoffice/about`) draws: the bounded
 * contexts and the integration events that wire them. It mirrors `docs/bounded-contexts.md` the same way
 * `roadmap.ts` mirrors `docs/product-roadmap.md`: plain typed data, no React or framework imports.
 *
 * Only identifiers live here, spelled as the model spells them in every language: the name of a context, a
 * term, an aggregate, an event, a payload. What a page says about them is in the `about` catalogue, found by
 * the keys below through `domainWords`.
 */

/** Coarse area used to group context cards on the page. */
export type ContextArea = "commercial" | "site" | "operations" | "finance" | "platform";

export interface DomainContext {
  /** Stable key; matches `roadmap.ts` `boundedContext` where one exists. */
  key: string;
  /** Absent for a group of services that is no context of the model: the catalogue names it. */
  name?: string;
  area: ContextArea;
  /** Domain terms the user speaks — the ubiquitous language of this context. */
  terms: string[];
  /** Aggregate roots / key entities (display only). */
  aggregates: string[];
  emits: string[];
  consumes: string[];
  /** Listens to every domain event rather than to named ones. */
  consumesEverything?: boolean;
  /** Roadmap module code(s) that build this context, when decided. */
  roadmap?: string;
}

/** A boundary-crossing integration event (mirror of the catalog in the doc). */
export type IntegrationEvent = { payload: string } & (
  | { name: string; emitter: string; consumers: string }
  /** Every context consumes it, to provision a tenant. */
  | { name: string; emitter: string; consumers?: undefined }
  /** Any event of any context. */
  | { name?: undefined; emitter?: undefined; consumers: string }
);

/** Display order of the areas on the page. */
export const AREA_ORDER: readonly ContextArea[] = [
  "commercial",
  "site",
  "operations",
  "finance",
  "platform",
];

export const domainContexts: DomainContext[] = [
  {
    key: "commercial",
    name: "Commercial",
    area: "commercial",
    terms: ["Lead", "Opportunity", "Campaign", "Account"],
    aggregates: ["Lead", "Opportunity", "Account", "Campaign", "Pipeline"],
    emits: ["opportunity.won", "lead.qualified", "campaign.launched"],
    consumes: ["organization.user.invited", "party.registered"],
    roadmap: "1.2",
  },
  {
    key: "tender",
    name: "TenderManagement",
    area: "commercial",
    terms: ["PublicTender", "BidDecision", "AwardStatus"],
    aggregates: ["PublicTender", "SubmissionDeadline", "TenderDocument", "BidDecision"],
    emits: ["tender.registered", "tender.awarded", "tender.lost"],
    consumes: ["budgeting.study.completed", "proposal.issued"],
    roadmap: "1.2b",
  },
  {
    key: "proposal",
    name: "CommercialProposal",
    area: "commercial",
    terms: ["Proposal", "ValidityPeriod", "CostEstimate"],
    aggregates: ["Proposal", "ProposalLine", "CostEstimate"],
    emits: ["proposal.issued", "proposal.accepted", "proposal.rejected"],
    consumes: ["budgeting.budget.approved", "commercial.opportunity.won"],
    roadmap: "1.2c",
  },
  {
    key: "operations",
    name: "Projects",
    area: "site",
    terms: ["Project", "Phase", "ProgressEntry"],
    aggregates: ["Project", "Phase", "Milestone", "Task"],
    emits: ["project.created", "phase.completed", "task.completed"],
    consumes: ["proposal.accepted", "tender.awarded", "commercial.opportunity.won"],
    roadmap: "1.3",
  },
  {
    key: "site-operations",
    name: "SiteOperations",
    area: "site",
    terms: ["Certification", "Measurement", "SiteDiary", "SafetyRecord"],
    aggregates: ["SiteDiary", "Certification", "Measurement", "Incident", "QualityCheck"],
    emits: ["certification.approved", "incident.raised", "measurement.approved"],
    consumes: ["projects.project.created", "workforce.time.logged", "resource.assigned"],
    roadmap: "1.3b",
  },
  {
    key: "operations-budgeting",
    name: "Budgeting & Configurator",
    area: "operations",
    terms: ["Budget", "Configuration", "PreBidStudy"],
    aggregates: ["Budget", "BudgetLine", "Configuration", "PreBidStudy"],
    emits: ["budget.approved", "study.completed", "configuration.priced"],
    consumes: ["projects.project.created", "tender.registered"],
    roadmap: "1.4 · 1.6",
  },
  {
    key: "operations-procurement",
    name: "Procurement & Inventory",
    area: "operations",
    terms: ["PurchaseOrder", "StockMovement", "Reservation"],
    aggregates: ["Supplier", "PurchaseOrder", "Material", "StockMovement"],
    emits: ["goods.received", "delivery.scheduled", "stock.below-reorder-point"],
    consumes: ["budgeting.budget.approved", "projects.project.created"],
    roadmap: "1.5",
  },
  {
    key: "resources",
    name: "Resources (Plant & Equipment)",
    area: "operations",
    terms: ["Machine", "Assignment", "InternalRate"],
    aggregates: ["Machine", "Vehicle", "Assignment", "MaintenanceLog"],
    emits: ["resource.assigned", "resource.maintenance-due"],
    consumes: ["projects.project.created"],
    roadmap: "2.8",
  },
  {
    key: "operations-workforce",
    name: "Workforce & Time Tracking",
    area: "operations",
    terms: ["WorkLog", "LaborRate"],
    aggregates: ["Employee", "Subcontractor", "WorkLog", "TimeEntry"],
    emits: ["time.logged", "worklog.submitted"],
    consumes: ["projects.task.assigned", "organization.member.added"],
    roadmap: "2.1",
  },
  {
    key: "backoffice",
    name: "Finance",
    area: "finance",
    terms: ["Invoice", "Payment", "CostEntry"],
    aggregates: ["Bank", "BankAccount", "Invoice", "Payment", "CostEntry"],
    emits: ["invoice.issued", "invoice.paid", "project.budget-exceeded"],
    consumes: ["proposal.accepted", "certification.approved", "goods.received"],
    roadmap: "2.3",
  },
  {
    key: "cost-allocation",
    name: "Cost Allocation",
    area: "finance",
    terms: ["CostCenter", "AllocationRule"],
    aggregates: ["CostCenter", "AllocationRule", "AllocationRun", "AllocationEntry"],
    emits: ["cost.allocated", "allocation.run"],
    consumes: ["time.logged", "goods.received", "resource.assigned"],
    roadmap: "2.5",
  },
  {
    key: "commissions",
    name: "Commissions",
    area: "finance",
    terms: ["CommissionPlan", "CommissionAccrual"],
    aggregates: ["CommissionPlan", "Beneficiary", "CommissionAccrual", "Settlement"],
    emits: ["commission.accrued", "commission.settled"],
    consumes: ["commercial.opportunity.won", "finance.invoice.paid"],
    roadmap: "2.7",
  },
  {
    key: "organization",
    name: "Organization & Party",
    area: "platform",
    terms: ["Organization", "Party", "PartyRole"],
    aggregates: ["Organization", "User", "Team", "Party", "PartyRole"],
    emits: ["organization.provisioned", "user.invited", "party.registered"],
    consumes: [],
    roadmap: "1.1",
  },
  {
    key: "portals",
    name: "External Portals",
    area: "platform",
    terms: ["PortalAccess", "AccessScope"],
    aggregates: ["PortalAccess", "PortalInvitation", "ScopedSession"],
    emits: ["portal-access.granted", "portal.action-submitted"],
    consumes: ["organization.user.invited"],
    roadmap: "2.6",
  },
  {
    key: "shared",
    area: "platform",
    terms: ["FeatureFlag", "AutomationRule", "Notification"],
    aggregates: ["Notification", "FeatureFlag", "AutomationRule", "AuditEntry", "Document"],
    emits: ["notification.created", "feature-flag.toggled", "automation.rule-fired"],
    consumes: [],
    consumesEverything: true,
    roadmap: "0.7 · 3.x · 4.x",
  },
];

export const integrationEvents: IntegrationEvent[] = [
  {
    name: "organization.provisioned",
    emitter: "Organization",
    payload: "organizationId, name, locale",
  },
  {
    name: "party.registered",
    emitter: "Party (kernel)",
    payload: "partyId, legalName, taxId, kinds[]",
    consumers: "Commercial, Procurement, Workforce, Finance",
  },
  {
    name: "commercial.opportunity.won",
    emitter: "Commercial",
    payload: "opportunityId, partyId, amount, organizationId",
    consumers: "CommercialProposal, Projects, Finance, Commissions",
  },
  {
    name: "tender.awarded",
    emitter: "TenderManagement",
    payload: "tenderId, partyId, studyId, proposalId",
    consumers: "Projects, Budgeting, Notifications",
  },
  {
    name: "proposal.accepted",
    emitter: "CommercialProposal",
    payload: "proposalId, opportunityId/tenderId, budgetId, total",
    consumers: "Projects, Finance",
  },
  {
    name: "projects.project.created",
    emitter: "Projects",
    payload: "projectId, partyId, organizationId",
    consumers: "Budgeting, Procurement, Workforce, Resources, SiteOps, DMS",
  },
  {
    name: "budgeting.budget.approved",
    emitter: "Budgeting",
    payload: "budgetId, projectId, total",
    consumers: "Procurement, Finance, CommercialProposal",
  },
  {
    name: "site-operations.certification.approved",
    emitter: "SiteOperations",
    payload: "certificationId, projectId, period, amount",
    consumers: "Finance, Reporting",
  },
  {
    name: "procurement.goods.received",
    emitter: "Procurement",
    payload: "poId, projectId, lines[]",
    consumers: "Finance, Reporting",
  },
  {
    name: "procurement.delivery.scheduled",
    emitter: "Procurement",
    payload: "poId, projectId, expectedDate",
    consumers: "Notifications, SiteOperations",
  },
  {
    name: "workforce.time.logged",
    emitter: "Workforce",
    payload: "timeEntryId, taskId, projectId, hours, cost",
    consumers: "Finance, Projects, Cost Allocation, Reporting",
  },
  {
    name: "resource.assigned",
    emitter: "Resources",
    payload: "assignmentId, resourceId, projectId, rate",
    consumers: "Finance, Cost Allocation, SiteOperations",
  },
  {
    name: "finance.invoice.paid",
    emitter: "Finance",
    payload: "invoiceId, partyId, amount",
    consumers: "Commissions, Reporting, Notifications",
  },
  {
    name: "finance.project.budget-exceeded",
    emitter: "Finance",
    payload: "projectId, budget, actual",
    consumers: "Notifications, Automation, Reporting",
  },
  {
    payload: "—",
    consumers: "Audit, Reporting, Automation, Notifications",
  },
];

/** Contexts in the given area, in declaration order. */
export function contextsByArea(area: ContextArea): DomainContext[] {
  return domainContexts.filter((context) => context.area === area);
}
