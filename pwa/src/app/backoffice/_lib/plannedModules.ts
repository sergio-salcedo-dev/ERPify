import { Routes } from "@/context/shared/routing/domain/Routes";

/**
 * A back-office route that is reserved in the navigation but whose module is not built yet.
 *
 * The registry is what makes the navigation honest: the sidebar marks every entry whose path is
 * listed here as "Soon", and the route itself renders {@link PlannedModulePage} instead of an empty
 * heading — so an operator learns that a module does not exist yet from the menu, before clicking,
 * rather than from a blank page after it. Shipping a module means deleting its line here; nothing
 * else has to be told.
 */
export interface PlannedModule {
  /** The route the module will live at — the same string its menu entry points at. */
  path: string;
  /**
   * The roadmap module that owns this surface. Its user needs are what the planned page lists as
   * "what it will cover", read from the roadmap rather than restated, so the two cannot drift.
   */
  roadmapCode?: string;
}

const BASE = Routes.BACKOFFICE;

export const PlannedModules = {
  CLIENTS: {
    path: `${BASE}/clients`,
    roadmapCode: "1.2",
  },
  FOLLOW_UPS: { path: `${BASE}/follow-ups`, roadmapCode: "1.2" },
  QUOTES: {
    path: `${BASE}/quotes`,
    roadmapCode: "1.2c",
  },
  ORDERS: { path: `${BASE}/orders`, roadmapCode: "1.2" },
  DELIVERY_NOTES: { path: `${BASE}/delivery-notes`, roadmapCode: "1.5" },
  PRICING: { path: `${BASE}/pricing`, roadmapCode: "1.6" },
  COMMISSIONS: { path: `${BASE}/commissions`, roadmapCode: "2.7" },
  PROJECTS: {
    path: `${BASE}/projects`,
    roadmapCode: "1.3",
  },
  TASKS: { path: `${BASE}/tasks`, roadmapCode: "1.3" },
  PAVEMENT_SYSTEMS: {
    path: `${BASE}/pavement-systems`,
    roadmapCode: "1.6",
  },
  CONFIGURATOR: {
    path: `${BASE}/configurator`,
    roadmapCode: "1.6",
  },
  PAVEMENT_STUDIES: {
    path: `${BASE}/pavement-studies`,
    roadmapCode: "1.4",
  },
  SUPPLIERS: {
    path: `${BASE}/suppliers`,
    roadmapCode: "1.5",
  },
  PURCHASE_ORDERS: {
    path: `${BASE}/purchase-orders`,
    roadmapCode: "1.5",
  },
  PRODUCTS: { path: `${BASE}/products`, roadmapCode: "1.5" },
  CATALOG: { path: `${BASE}/catalog`, roadmapCode: "1.5" },
  BRANDS: {
    path: `${BASE}/catalog/brands`,
    roadmapCode: "1.5",
  },
  STOCK: { path: `${BASE}/catalog/stock`, roadmapCode: "1.5" },
  DEPARTMENTS: { path: `${BASE}/catalog/departments`, roadmapCode: "1.1" },
  INVOICES: {
    path: `${BASE}/invoices`,
    roadmapCode: "2.3",
  },
  FINANCE: { path: `${BASE}/finance`, roadmapCode: "2.3" },
  TRANSACTIONS: {
    path: `${BASE}/finance/transactions`,
    roadmapCode: "2.3",
  },
  CASH_FLOW: { path: `${BASE}/finance/cash-flow`, roadmapCode: "2.3" },
  PROJECT_COSTS: {
    path: `${BASE}/finance/accounting`,
    roadmapCode: "2.5",
  },
  BUDGET_VS_ACTUALS: {
    path: `${BASE}/finance/control`,
    roadmapCode: "1.4",
  },
  AI_REPORTS: { path: `${BASE}/ai-reports`, roadmapCode: "4.2" },
  EMPLOYEES: { path: `${BASE}/companies/employees`, roadmapCode: "2.1" },
  CLIENT_PORTAL: { path: `${BASE}/portal`, roadmapCode: "2.6" },
  PROVIDER_PORTAL: { path: `${BASE}/provider`, roadmapCode: "2.6" },
  SETTINGS: { path: `${BASE}/settings` },
  FEATURES: {
    path: `${BASE}/settings/features`,
    roadmapCode: "3.3",
  },
  TECHNICAL_EXPLORER: { path: `${BASE}/docs` },
  DATA_DICTIONARY: { path: `${BASE}/docs/dictionary` },
  NOTIFICATIONS: {
    path: `${Routes.PROFILE}/notifications`,
    roadmapCode: "3.2",
  },
} as const satisfies Record<string, PlannedModule>;

const PLANNED_PATHS: ReadonlySet<string> = new Set(
  Object.values(PlannedModules).map((module) => module.path),
);

/**
 * Whether `path` is a reserved route whose module is not built yet. Exact match: a planned parent
 * never makes a live child planned, and the reverse.
 */
export function isPlannedPath(path: string): boolean {
  return PLANNED_PATHS.has(path);
}
