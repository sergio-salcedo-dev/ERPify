import { describe, expect, it, vi } from "vitest";
import { screen } from "@testing-library/react";
import { renderServerWithIntl, renderWithIntl } from "../../_intl";

vi.mock("next-intl/server", () => import("../../_intlServer"));

// The dashboard offers the pages the session may open, so it reads the session; this file renders
// pages outside any provider, and an anonymous session is enough to prove the module mounts.
vi.mock("@/context/shared/access/application/useSession", () => ({
  useSession: () => ({ session: null, status: "unauthenticated" }),
}));
import BankAccountsLayout, {
  generateMetadata as bankAccountsLayoutMeta,
} from "@/app/backoffice/bank-accounts/layout";
import BankAccountDetailLayout, {
  generateMetadata as bankAccountDetailLayoutMeta,
} from "@/app/backoffice/bank-accounts/[id]/layout";
import BankAccountEditLayout, {
  generateMetadata as bankAccountEditLayoutMeta,
} from "@/app/backoffice/bank-accounts/[id]/edit/layout";
import BanksLayout, { generateMetadata as banksLayoutMeta } from "@/app/backoffice/banks/layout";
import BankDetailLayout, {
  generateMetadata as bankDetailLayoutMeta,
} from "@/app/backoffice/banks/[id]/layout";
import BankAccountsListLayout, {
  generateMetadata as bankAccountsListLayoutMeta,
} from "@/app/backoffice/banks/[id]/accounts/layout";
import BankAccountEditNestedLayout, {
  generateMetadata as bankAccountEditNestedLayoutMeta,
} from "@/app/backoffice/banks/[id]/accounts/[accountId]/edit/layout";
import BankEditLayout, {
  generateMetadata as bankEditLayoutMeta,
} from "@/app/backoffice/banks/[id]/edit/layout";
import HealthLayout, { generateMetadata as healthLayoutMeta } from "@/app/backoffice/health/layout";
import DashboardPage, { generateMetadata as dashboardPageMeta } from "@/app/backoffice/page";
import QuotesPage, { generateMetadata as quotesPageMeta } from "@/app/backoffice/quotes/page";
import CatalogPage, { generateMetadata as catalogPageMeta } from "@/app/backoffice/catalog/page";
import CatalogDepartmentsPage, {
  generateMetadata as catalogDepartmentsPageMeta,
} from "@/app/backoffice/catalog/departments/page";
import CatalogBrandsPage, {
  generateMetadata as catalogBrandsPageMeta,
} from "@/app/backoffice/catalog/brands/page";
import CatalogStockPage, {
  generateMetadata as catalogStockPageMeta,
} from "@/app/backoffice/catalog/stock/page";
import { generateMetadata as companiesPageMeta } from "@/app/backoffice/companies/page";
import CompaniesEmployeesPage, {
  generateMetadata as companiesEmployeesPageMeta,
} from "@/app/backoffice/companies/employees/page";
import { generateMetadata as auditPageMeta } from "@/app/backoffice/audit/page";
import PavementStudiesPage, {
  generateMetadata as pavementStudiesPageMeta,
} from "@/app/backoffice/pavement-studies/page";
import ConfiguratorPage, {
  generateMetadata as configuratorPageMeta,
} from "@/app/backoffice/configurator/page";
import DocsPage, { generateMetadata as docsPageMeta } from "@/app/backoffice/docs/page";
import DocsDictionaryPage, {
  generateMetadata as docsDictionaryPageMeta,
} from "@/app/backoffice/docs/dictionary/page";
import PavementSystemsPage, {
  generateMetadata as pavementSystemsPageMeta,
} from "@/app/backoffice/pavement-systems/page";
import AiReportsPage, {
  generateMetadata as aiReportsPageMeta,
} from "@/app/backoffice/ai-reports/page";
import ProjectsPage, { generateMetadata as projectsPageMeta } from "@/app/backoffice/projects/page";
import PricingPage, { generateMetadata as pricingPageMeta } from "@/app/backoffice/pricing/page";
import FinancePage, { generateMetadata as financePageMeta } from "@/app/backoffice/finance/page";
import FinanceCashFlowPage, {
  generateMetadata as financeCashFlowPageMeta,
} from "@/app/backoffice/finance/cash-flow/page";
import FinanceControlPage, {
  generateMetadata as financeControlPageMeta,
} from "@/app/backoffice/finance/control/page";
import FinanceTransactionsPage, {
  generateMetadata as financeTransactionsPageMeta,
} from "@/app/backoffice/finance/transactions/page";
import FinanceAccountingPage, {
  generateMetadata as financeAccountingPageMeta,
} from "@/app/backoffice/finance/accounting/page";
import TasksPage, { generateMetadata as tasksPageMeta } from "@/app/backoffice/tasks/page";
import CommissionsPage, {
  generateMetadata as commissionsPageMeta,
} from "@/app/backoffice/commissions/page";
import PurchaseOrdersPage, {
  generateMetadata as purchaseOrdersPageMeta,
} from "@/app/backoffice/purchase-orders/page";
import ProviderPage, { generateMetadata as providerPageMeta } from "@/app/backoffice/provider/page";
import InvoicesPage, { generateMetadata as invoicesPageMeta } from "@/app/backoffice/invoices/page";
import OrdersPage, { generateMetadata as ordersPageMeta } from "@/app/backoffice/orders/page";
import DeliveryNotesPage, {
  generateMetadata as deliveryNotesPageMeta,
} from "@/app/backoffice/delivery-notes/page";
import PortalPage, { generateMetadata as portalPageMeta } from "@/app/backoffice/portal/page";
import SuppliersPage, {
  generateMetadata as suppliersPageMeta,
} from "@/app/backoffice/suppliers/page";
import SettingsPage, { generateMetadata as settingsPageMeta } from "@/app/backoffice/settings/page";
import SettingsFeaturesPage, {
  generateMetadata as settingsFeaturesPageMeta,
} from "@/app/backoffice/settings/features/page";
import FollowUpsPage, {
  generateMetadata as followUpsPageMeta,
} from "@/app/backoffice/follow-ups/page";
import ClientsPage, { generateMetadata as clientsPageMeta } from "@/app/backoffice/clients/page";
import ProductsPage, { generateMetadata as productsPageMeta } from "@/app/backoffice/products/page";
import AboutPage, { generateMetadata as aboutPageMeta } from "@/app/backoffice/about/page";
import RoadmapPage, { generateMetadata as roadmapPageMeta } from "@/app/backoffice/roadmap/page";
import DocsFlowPage, {
  generateMetadata as docsFlowPageMeta,
} from "@/app/backoffice/docs/flow/page";

interface LayoutComponent {
  (props: Readonly<{ children: React.ReactNode }>): React.ReactNode;
}

interface PageComponent {
  (): React.ReactNode | Promise<React.ReactNode>;
}

/**
 * One entry per route, resolved by `tests/backoffice-route-titles.test.ts` (which reads the
 * source as text). That gate proves the title string exists and is distinct across routes; it
 * never imports or renders the module, so it contributes nothing to Vitest's own coverage of
 * these declarations. This does: the exact-title assertion catches the same accidental
 * deletion/typo the text-based gate is blind to from a different angle (a runtime import instead
 * of a static read), and the render assertion proves the module doesn't just declare a title —
 * it also mounts without throwing.
 */
const LAYOUTS: ReadonlyArray<{
  title: string;
  generateMetadata: () => Promise<{ title?: unknown }>;
  Layout: LayoutComponent;
}> = [
  { title: "Bank accounts", generateMetadata: bankAccountsLayoutMeta, Layout: BankAccountsLayout },
  {
    title: "Bank account detail",
    generateMetadata: bankAccountDetailLayoutMeta,
    Layout: BankAccountDetailLayout,
  },
  {
    title: "Edit bank account",
    generateMetadata: bankAccountEditLayoutMeta,
    Layout: BankAccountEditLayout,
  },
  { title: "Banks", generateMetadata: banksLayoutMeta, Layout: BanksLayout },
  { title: "Bank detail", generateMetadata: bankDetailLayoutMeta, Layout: BankDetailLayout },
  {
    title: "Accounts of the bank",
    generateMetadata: bankAccountsListLayoutMeta,
    Layout: BankAccountsListLayout,
  },
  {
    title: "Edit account",
    generateMetadata: bankAccountEditNestedLayoutMeta,
    Layout: BankAccountEditNestedLayout,
  },
  { title: "Edit bank", generateMetadata: bankEditLayoutMeta, Layout: BankEditLayout },
  { title: "System Health", generateMetadata: healthLayoutMeta, Layout: HealthLayout },
];

const PAGES: ReadonlyArray<{
  title: string;
  generateMetadata: () => Promise<{ title?: unknown }>;
  Page: PageComponent;
}> = [
  { title: "Dashboard", generateMetadata: dashboardPageMeta, Page: DashboardPage },
  { title: "Quotes", generateMetadata: quotesPageMeta, Page: QuotesPage },
  { title: "Catalog", generateMetadata: catalogPageMeta, Page: CatalogPage },
  {
    title: "Departments",
    generateMetadata: catalogDepartmentsPageMeta,
    Page: CatalogDepartmentsPage,
  },
  {
    title: "Brands & Manufacturers",
    generateMetadata: catalogBrandsPageMeta,
    Page: CatalogBrandsPage,
  },
  { title: "Stock Control", generateMetadata: catalogStockPageMeta, Page: CatalogStockPage },
  {
    title: "Employees",
    generateMetadata: companiesEmployeesPageMeta,
    Page: CompaniesEmployeesPage,
  },
  {
    title: "Technical Studies",
    generateMetadata: pavementStudiesPageMeta,
    Page: PavementStudiesPage,
  },
  {
    title: "Pavement Configurator",
    generateMetadata: configuratorPageMeta,
    Page: ConfiguratorPage,
  },
  { title: "Technical Explorer", generateMetadata: docsPageMeta, Page: DocsPage },
  { title: "Data Dictionary", generateMetadata: docsDictionaryPageMeta, Page: DocsDictionaryPage },
  {
    title: "Systems Catalog",
    generateMetadata: pavementSystemsPageMeta,
    Page: PavementSystemsPage,
  },
  { title: "AI Reports", generateMetadata: aiReportsPageMeta, Page: AiReportsPage },
  { title: "Projects", generateMetadata: projectsPageMeta, Page: ProjectsPage },
  { title: "Price Lists", generateMetadata: pricingPageMeta, Page: PricingPage },
  { title: "Finance", generateMetadata: financePageMeta, Page: FinancePage },
  { title: "Cash Flow", generateMetadata: financeCashFlowPageMeta, Page: FinanceCashFlowPage },
  {
    title: "Budget vs Actuals",
    generateMetadata: financeControlPageMeta,
    Page: FinanceControlPage,
  },
  {
    title: "Transactions",
    generateMetadata: financeTransactionsPageMeta,
    Page: FinanceTransactionsPage,
  },
  {
    title: "Project Costs",
    generateMetadata: financeAccountingPageMeta,
    Page: FinanceAccountingPage,
  },
  { title: "Tasks", generateMetadata: tasksPageMeta, Page: TasksPage },
  { title: "Commissions", generateMetadata: commissionsPageMeta, Page: CommissionsPage },
  { title: "Purchase Orders", generateMetadata: purchaseOrdersPageMeta, Page: PurchaseOrdersPage },
  { title: "Provider Portal", generateMetadata: providerPageMeta, Page: ProviderPage },
  { title: "Invoicing", generateMetadata: invoicesPageMeta, Page: InvoicesPage },
  { title: "Sales Orders", generateMetadata: ordersPageMeta, Page: OrdersPage },
  { title: "Delivery Notes", generateMetadata: deliveryNotesPageMeta, Page: DeliveryNotesPage },
  { title: "Client Portal", generateMetadata: portalPageMeta, Page: PortalPage },
  { title: "Suppliers", generateMetadata: suppliersPageMeta, Page: SuppliersPage },
  { title: "Settings", generateMetadata: settingsPageMeta, Page: SettingsPage },
  {
    title: "Features & Modules",
    generateMetadata: settingsFeaturesPageMeta,
    Page: SettingsFeaturesPage,
  },
  { title: "Follow-ups", generateMetadata: followUpsPageMeta, Page: FollowUpsPage },
  { title: "Clients", generateMetadata: clientsPageMeta, Page: ClientsPage },
  { title: "Products Catalog", generateMetadata: productsPageMeta, Page: ProductsPage },
  { title: "About ERPify", generateMetadata: aboutPageMeta, Page: AboutPage },
  { title: "Product Roadmap", generateMetadata: roadmapPageMeta, Page: RoadmapPage },
  { title: "How ERPify Works", generateMetadata: docsFlowPageMeta, Page: DocsFlowPage },
];

/**
 * Metadata-only: each page's own screen already has dedicated render coverage elsewhere
 * (`auditInvestigationScreen.test.tsx`, `companies/organizationPage.test.tsx`), and rendering the thin
 * `page.tsx` wrapper here would only add a router or session mock this file otherwise has no reason to carry.
 */
const METADATA_ONLY_PAGES: ReadonlyArray<{
  title: string;
  generateMetadata: () => Promise<{ title?: unknown }>;
}> = [
  { title: "Audit Logs", generateMetadata: auditPageMeta },
  { title: "My organization", generateMetadata: companiesPageMeta },
];

describe("Back-office route metadata", () => {
  it.each(METADATA_ONLY_PAGES)(
    "$title page declares its title",
    async ({ title, generateMetadata }) => {
      expect((await generateMetadata()).title).toBe(title);
    },
  );

  it.each(LAYOUTS)(
    "$title layout declares its title and passes children through",
    async ({ title, generateMetadata, Layout }) => {
      expect((await generateMetadata()).title).toBe(title);
      renderWithIntl(<Layout>{`${title} child`}</Layout>);
      expect(screen.getByText(`${title} child`)).toBeInTheDocument();
    },
  );

  it.each(PAGES)(
    "$title page declares its title and renders",
    async ({ title, generateMetadata, Page }) => {
      expect((await generateMetadata()).title).toBe(title);
      await renderServerWithIntl(<Page />);
      expect(document.body.textContent).not.toBe("");
    },
  );
});
