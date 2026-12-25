import { expect, test as anonymous, type Page } from "@playwright/test";
import { VIEWPORT_DESKTOP, VIEWPORT_MOBILE } from "../constants";
import { test } from "../fixtures/authenticatedTest";
import { withPreferencesOfItsOwn } from "../fixtures/preferences";
import { expectNoSidewaysScroll, expectSpanishPage, SPANISH } from "../helpers/spanish-pages";

const VIEWPORT_TABLET = { width: 768, height: 1024 };
const EVERY_WIDTH = [VIEWPORT_MOBILE, VIEWPORT_TABLET, VIEWPORT_DESKTOP];

const DOCUMENT_ID = "0190e9c2-7b5a-7d40-9c8f-2f9b5d3e1c01";

/** No page of its own scrolls sideways, at any width; the widths are those the navigation changes at. */
async function expectFitsEveryWidth(page: Page): Promise<void> {
  for (const viewport of EVERY_WIDTH) {
    await page.setViewportSize(viewport);
    await expect(page.getByRole("heading", { level: 1 })).toBeVisible();
    await expectNoSidewaysScroll(page);
  }
}

async function openPublicMenu(page: Page): Promise<void> {
  await page.getByRole("button", { name: "Abrir el menú de navegación" }).click();
  await expect(page.getByRole("button", { name: "Cerrar el menú de navegación" })).toBeVisible();
}

anonymous.describe("Public pages in Spanish", () => {
  anonymous.use({ storageState: { cookies: [], origins: [] } });

  anonymous.beforeEach(async ({ context, baseURL }) => {
    await context.addCookies([{ ...SPANISH, url: baseURL }]);
  });

  anonymous("the landing says what it sells and leads to sign-in and status", async ({ page }) => {
    await page.goto("/");
    await expectSpanishPage(
      page,
      "ERP para la construcción",
      page.getByRole("link", { name: "Iniciar sesión" }),
    );
    await expect(page).toHaveTitle("Erpify - ERP/CRM para la construcción");
    await expectFitsEveryWidth(page);

    await page.setViewportSize(VIEWPORT_MOBILE);
    await openPublicMenu(page);
    await expectNoSidewaysScroll(page);
    await page.getByTestId("navbar__link-status--mobile").click();
    await expect(page).toHaveURL(/\/status$/);

    await page.setViewportSize(VIEWPORT_DESKTOP);
    await page.getByRole("link", { name: "Iniciar sesión" }).click();
    await expect(page).toHaveURL(/\/login/);
  });

  anonymous("the status page reports in Spanish and fits every width", async ({ page }) => {
    await page.goto("/status");
    await expectSpanishPage(
      page,
      "Estado del servicio",
      page.getByText("Todos los sistemas en funcionamiento"),
    );
    await expectFitsEveryWidth(page);
  });

  anonymous("an outage of sign-in is told without breaking the navigation", async ({ page }) => {
    await page.route("**/api/v1/me", (route) => route.fulfill({ status: 503 }));
    await page.goto("/");
    await expect(page.getByTestId("navbar__session-unavailable")).toHaveText(
      /Inicio de sesión no disponible temporalmente/,
    );
    await expectFitsEveryWidth(page);

    await page.setViewportSize(VIEWPORT_MOBILE);
    await openPublicMenu(page);
    await expect(
      page.getByTestId("navbar__session-unavailable--mobile").getByRole("button", {
        name: "Reintentar",
      }),
    ).toBeVisible();
    await expectNoSidewaysScroll(page);
  });

  anonymous("a visitor changes the language without signing in", async ({ page }) => {
    await page.setViewportSize(VIEWPORT_MOBILE);
    await page.goto("/");
    await openPublicMenu(page);
    await page.getByTestId("navbar__language--mobile--en").click();
    await expect(page.getByRole("heading", { level: 1 })).toHaveText("ERP for Construction");
    await expect(page.locator("html")).toHaveAttribute("lang", "en");
    // The menu the choice was made in is still open, in the language chosen.
    await expect(page.getByRole("button", { name: "Close navigation menu" })).toBeVisible();
  });
});

test.describe("Organization, health, planned modules and document preview in Spanish", () => {
  test.beforeEach(async ({ context, baseURL }) => {
    await withPreferencesOfItsOwn(context);
    await context.addCookies([{ ...SPANISH, url: baseURL }]);
  });

  for (const { path, heading, loaded } of [
    {
      path: "/backoffice/companies",
      heading: "Mi organización",
      loaded: (page: Page) => page.getByRole("table", { name: "Miembros de la organización" }),
    },
    {
      path: "/backoffice/health",
      heading: "Estado del sistema",
      loaded: (page: Page) => page.getByText("Todos los sistemas en funcionamiento"),
    },
    {
      path: "/backoffice/invoices",
      heading: "Facturación",
      loaded: (page: Page) =>
        page.getByText("Emitir y controlar las facturas de clientes y proveedores."),
    },
    {
      path: "/backoffice/configurator",
      heading: "Configurador de pavimentos",
      loaded: (page: Page) => page.getByText("Configurador y precios dinámicos"),
    },
  ]) {
    test(`${path} speaks Spanish and fits every width`, async ({ page }) => {
      await page.goto(path);
      await expectSpanishPage(page, heading, loaded(page));
      await expectFitsEveryWidth(page);
    });
  }

  test("the organization page leads to the register it names", async ({ page }) => {
    await page.goto("/backoffice/companies");
    await page.getByRole("link", { name: "registro de usuarios" }).click();
    await expect(page).toHaveURL(/\/backoffice\/users$/);
  });

  test("a preview that cannot be shown says so and fits every width", async ({ page }) => {
    await page.route(`**/api/v1/documents/${DOCUMENT_ID}/preview/**`, (route) =>
      route.fulfill({ status: 404 }),
    );
    await page.goto(`/backoffice/documents/${DOCUMENT_ID}/preview?page=2`);
    await expectSpanishPage(
      page,
      "Vista previa del documento",
      page.getByRole("button", { name: "Reintentar" }),
    );
    await expect(page.getByRole("link", { name: "Página anterior" })).toBeVisible();
    await expectFitsEveryWidth(page);
  });
});
