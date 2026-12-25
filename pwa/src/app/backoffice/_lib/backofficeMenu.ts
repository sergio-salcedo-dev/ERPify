import { useMemo } from "react";
import { useTranslations } from "next-intl";
import {
  LucideIcon,
  LayoutDashboard,
  Users,
  Activity,
  ShoppingCart,
  FileText,
  Truck,
  Tag,
  Coins,
  SlidersVertical,
  Layers,
  Grid3x3,
  ClipboardList,
  HardHat,
  SquareCheckBig,
  Landmark,
  RefreshCw,
  Receipt,
  DollarSign,
  ChartPie,
  BarChart3,
  Bot,
  Rocket,
  Package,
  Factory,
  Warehouse,
  Handshake,
  PackageSearch,
  Building2,
  Network,
  ShieldCheck,
  CircleUser,
  BookOpen,
  Code,
  Database,
  Settings as SettingsIcon,
  History,
  Bell,
  LogOut,
  User,
  Wallet,
  Wrench,
  MonitorSmartphone,
  Info,
} from "lucide-react";
import { Routes } from "@/context/shared/routing/domain/Routes";
import { Permission } from "@/context/shared/access/domain/Permission";
import { bankRoutes } from "@/app/backoffice/banks/_lib/bankRoutes";
import { organizationRoutes } from "@/app/backoffice/companies/_lib/organizationRoutes";
import { bankAccountRoutes } from "@/app/backoffice/bank-accounts/_lib/bankAccountRoutes";
import { isDevToolsAvailable } from "@/context/shared/dev-tools/domain/isDevToolsAvailable";

/**
 * What a menu entry *means*, when that is not simply "go to `path`". An entry without one is
 * a plain link; the layout's navigation handler branches on this and never on the destination,
 * so where sign-out lands stays a routing detail rather than the trigger.
 */
export type NavAction = "sign-out";

/**
 * The permission an entry needs before it is painted. Declared on both levels because either can
 * point at a gated surface. It is an affordance filter and nothing more: the page behind the entry
 * keeps its own gate, since a URL can always be typed — hiding a door is not locking it.
 *
 * Exported so the one filter that reads it binds to the NAMED type: spelled structurally at the filter, a
 * second field added here would be advertised by every entry and honoured by nothing.
 */
export interface NavPermission {
  permission?: Permission;
}

export interface NavSubItem extends NavPermission {
  name: string;
  path: string;
  icon?: LucideIcon;
  testId?: string;
  action?: NavAction;
}

export interface NavItem extends NavPermission {
  name: string;
  icon: LucideIcon;
  path: string;
  subItems?: NavSubItem[];
  testId?: string;
}

export interface NavGroup {
  /** Identifies the group whatever language its label is in, so a language switch re-renders it in place. */
  id: string;
  label: string;
  items: NavItem[];
}

const BASE = Routes.BACKOFFICE;

/** Titles for {@link sectionTitleFor}, in the reader's language. */
export interface SectionTitles {
  /** `[path, title]`, one per section; the consumer picks the longest match. */
  rules: ReadonlyArray<readonly [string, string]>;
  /** What the back-office root is called. It prefixes every path, so it is never a rule. */
  root: string;
  /** What a path no rule covers is called. */
  fallback: string;
}

export interface BackofficeMenu {
  groups: readonly NavGroup[];
  account: NavItem;
  sectionTitles: SectionTitles;
}

/**
 * `[path, title]` rules for {@link sectionTitleFor}, derived from the menu so
 * the titles never drift from the navigation. For each item the parent rule is
 * emitted first and then its sub-items, so a sub-item that shares its parent's
 * path (the ERP convention) wins with the more specific leaf name. The
 * Dashboard root (`/backoffice`) and the Logout target (`/`) are skipped: as
 * prefixes of every path they would shadow the whole tree. Order is irrelevant
 * here — the consumer re-sorts longest-match-first.
 *
 * `landings` titles the bare parent segments that group nested routes but are not
 * menu entries (e.g. `/finance`, reachable by URL truncation).
 */
function sectionTitleRules(
  items: readonly NavItem[],
  landings: ReadonlyArray<readonly [string, string]>,
): ReadonlyArray<readonly [string, string]> {
  const rules = new Map<string, string>();
  const add = (path: string, name: string): void => {
    if (path === BASE || path === Routes.HOME) return;
    rules.set(path, name);
  };
  for (const item of items) {
    add(item.path, item.name);
    item.subItems?.forEach((sub) => add(sub.path, sub.name));
  }
  landings.forEach(([path, name]) => add(path, name));
  return [...rules.entries()];
}

/**
 * Single source of truth for the back-office navigation, named in the reader's language. The
 * sidebar, the mobile drawer, the "Go to" palette, the dashboard and the top-bar title all read it,
 * so none of them can drift from another.
 *
 * An entry that opens a route by its own name asks for the route's (`routes`), which is also the
 * document title and the planned page's heading; only a name the menu alone uses is the shell's.
 */
export function useBackofficeMenu(): BackofficeMenu {
  const t = useTranslations("shell");
  const routes = useTranslations("routes");

  return useMemo(() => {
    const groups: NavGroup[] = [
      {
        id: "home",
        label: t("menu.home"),
        items: [{ name: routes("dashboard"), icon: LayoutDashboard, path: BASE }],
      },
      {
        id: "salesAndCrm",
        label: t("menu.salesAndCrm"),
        items: [
          {
            name: t("menu.customers"),
            icon: Users,
            path: `${BASE}/clients`,
            subItems: [
              { name: routes("clients"), path: `${BASE}/clients`, icon: Users },
              { name: routes("followUps"), path: `${BASE}/follow-ups`, icon: Activity },
            ],
          },
          {
            name: t("menu.sales"),
            icon: ShoppingCart,
            path: `${BASE}/quotes`,
            subItems: [
              { name: routes("quotes"), path: `${BASE}/quotes`, icon: FileText },
              { name: routes("orders"), path: `${BASE}/orders`, icon: ShoppingCart },
              { name: routes("deliveryNotes"), path: `${BASE}/delivery-notes`, icon: Truck },
              { name: routes("pricing"), path: `${BASE}/pricing`, icon: Tag },
              { name: routes("commissions"), path: `${BASE}/commissions`, icon: Coins },
            ],
          },
        ],
      },
      {
        id: "projects",
        label: t("menu.projects"),
        items: [
          { name: routes("projects"), icon: HardHat, path: `${BASE}/projects` },
          { name: routes("tasks"), icon: SquareCheckBig, path: `${BASE}/tasks` },
          {
            name: t("menu.technicalOffice"),
            icon: SlidersVertical,
            path: `${BASE}/pavement-systems`,
            subItems: [
              { name: routes("pavementSystems"), path: `${BASE}/pavement-systems`, icon: Layers },
              { name: routes("configurator"), path: `${BASE}/configurator`, icon: Grid3x3 },
              {
                name: routes("pavementStudies"),
                path: `${BASE}/pavement-studies`,
                icon: ClipboardList,
              },
            ],
          },
        ],
      },
      {
        id: "purchasingAndInventory",
        label: t("menu.purchasingAndInventory"),
        items: [
          { name: routes("suppliers"), icon: Handshake, path: `${BASE}/suppliers` },
          { name: routes("purchaseOrders"), icon: PackageSearch, path: `${BASE}/purchase-orders` },
          { name: routes("products"), icon: Package, path: `${BASE}/products` },
          { name: routes("brands"), icon: Factory, path: `${BASE}/catalog/brands` },
          { name: routes("stock"), icon: Warehouse, path: `${BASE}/catalog/stock` },
        ],
      },
      {
        id: "finance",
        label: t("menu.finance"),
        items: [
          { name: routes("invoices"), icon: Receipt, path: `${BASE}/invoices` },
          {
            name: t("menu.treasury"),
            icon: Landmark,
            path: bankRoutes.list,
            subItems: [
              { name: routes("banks"), path: bankRoutes.list, icon: Building2 },
              { name: t("menu.bankAccounts"), path: bankAccountRoutes.list, icon: Wallet },
              {
                name: routes("transactions"),
                path: `${BASE}/finance/transactions`,
                icon: RefreshCw,
              },
              { name: routes("cashFlow"), path: `${BASE}/finance/cash-flow`, icon: DollarSign },
            ],
          },
          { name: routes("projectCosts"), icon: ChartPie, path: `${BASE}/finance/accounting` },
        ],
      },
      {
        id: "organizationAndPeople",
        label: t("menu.organizationAndPeople"),
        items: [
          {
            name: t("menu.organization"),
            icon: Building2,
            path: organizationRoutes.profile,
            subItems: [
              {
                name: routes("organization"),
                path: organizationRoutes.profile,
                icon: Building2,
                permission: Permission.ORGANIZATION_READ,
              },
              { name: routes("employees"), path: `${BASE}/companies/employees`, icon: Users },
              { name: routes("departments"), path: `${BASE}/catalog/departments`, icon: Network },
            ],
          },
          {
            name: t("menu.externalPortals"),
            icon: ShieldCheck,
            path: `${BASE}/portal`,
            subItems: [
              { name: routes("clientPortal"), path: `${BASE}/portal`, icon: CircleUser },
              { name: routes("providerPortal"), path: `${BASE}/provider`, icon: Truck },
            ],
          },
        ],
      },
      {
        id: "insights",
        label: t("menu.insights"),
        items: [
          {
            name: t("menu.reportsAndAnalytics"),
            icon: BarChart3,
            path: `${BASE}/finance/control`,
            subItems: [
              { name: routes("budgetVsActuals"), path: `${BASE}/finance/control`, icon: Activity },
              { name: routes("aiReports"), path: `${BASE}/ai-reports`, icon: Bot },
            ],
          },
        ],
      },
      {
        id: "system",
        label: t("menu.system"),
        items: [
          {
            name: t("menu.configuration"),
            icon: SettingsIcon,
            path: `${BASE}/users`,
            subItems: [
              {
                name: routes("users"),
                path: `${BASE}/users`,
                icon: Users,
                permission: Permission.USERS_READ,
              },
              {
                name: routes("features"),
                path: `${BASE}/settings/features`,
                icon: SlidersVertical,
              },
              {
                name: routes("audit"),
                path: `${BASE}/audit`,
                icon: History,
                permission: Permission.AUDIT_TRAIL_READ,
              },
              { name: routes("health"), path: `${BASE}/health`, icon: Activity },
            ],
          },
        ],
      },
      {
        id: "helpAndGuides",
        label: t("menu.helpAndGuides"),
        items: [
          { name: routes("about.title"), icon: Info, path: `${BASE}/about` },
          { name: routes("flow.title"), icon: BookOpen, path: `${BASE}/docs/flow` },
          { name: routes("roadmap.title"), icon: Rocket, path: `${BASE}/roadmap` },
          { name: routes("technicalExplorer"), icon: Code, path: `${BASE}/docs` },
          { name: routes("dataDictionary"), icon: Database, path: `${BASE}/docs/dictionary` },
        ],
      },
      // Dev/QA-only group. Absent from production builds via the same
      // `isDevToolsAvailable()` gate that guards the route at `app/dev-tools`.
      ...(isDevToolsAvailable()
        ? [
            {
              id: "development",
              label: t("menu.development"),
              items: [
                {
                  name: t("menu.devTools"),
                  icon: Wrench,
                  path: Routes.DEV_TOOLS,
                  testId: "bo-layout__sidebar-dev-tools",
                },
              ],
            },
          ]
        : []),
    ];

    // The account entry is pinned to the sidebar footer, apart from the scrolling groups. Logout
    // carries `action: "sign-out"`, which is the only thing that triggers it — so an ordinary entry
    // may point at `Routes.HOME` without revoking anything. Its own `path` is inert on that branch:
    // the handler hard-codes the destination, and a test pins the two to agree.
    //
    // "My profile" repeats the parent's own path on purpose: an expanded desktop sidebar only
    // toggles the sub-item list when the parent is clicked, so the account landing page is
    // unreachable from that state without an explicit leaf of its own.
    const account: NavItem = {
      name: t("menu.userProfile"),
      icon: User,
      path: Routes.PROFILE,
      subItems: [
        {
          name: routes("profile"),
          path: Routes.PROFILE,
          icon: User,
          testId: "bo-layout__sidebar-profile",
        },
        {
          name: routes("notifications"),
          path: `${Routes.PROFILE}/notifications`,
          icon: Bell,
          testId: "bo-layout__sidebar-notifications",
        },
        {
          name: routes("sessions"),
          path: `${Routes.PROFILE}/sessions`,
          icon: MonitorSmartphone,
          testId: "bo-layout__sidebar-sessions",
        },
        {
          name: t("menu.settings"),
          path: `${Routes.PROFILE}/settings`,
          icon: SettingsIcon,
          testId: "bo-layout__sidebar-settings",
        },
        {
          name: t("menu.logout"),
          path: Routes.HOME,
          icon: LogOut,
          testId: "bo-layout__sidebar-logout",
          action: "sign-out",
        },
      ],
    };

    const rules = sectionTitleRules(
      [...groups.flatMap((group) => group.items), account],
      [
        [`${BASE}/finance`, routes("finance")],
        [`${BASE}/catalog`, routes("catalog")],
        [`${BASE}/settings`, routes("settings")],
      ],
    );

    return {
      groups,
      account,
      sectionTitles: { rules, root: routes("dashboard"), fallback: t("backOffice") },
    };
  }, [t, routes]);
}
