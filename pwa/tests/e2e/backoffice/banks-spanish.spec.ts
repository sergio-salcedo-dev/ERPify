import { expect, type Page } from "@playwright/test";
import { test } from "../fixtures/authenticatedTest";
import { VIEWPORT_DESKTOP, VIEWPORT_MOBILE } from "../constants";
import { SAMPLE_BANK_A, mockBanksApi } from "../fixtures/banks-api";
import { ACTIVE_ACCOUNT, SAMPLE_BANK_ID, mockBankAccountsApi } from "../fixtures/bank-accounts-api";
import { withPreferencesOfItsOwn } from "../fixtures/preferences";
import { ACME_CHECKING, mockBankAccountsListApi } from "../fixtures/bank-accounts-list-api";

const LOCALE_COOKIE = "erpify-locale";

async function chooseSpanish(page: Page, baseURL: string | undefined): Promise<void> {
  await page.context().addCookies([{ name: LOCALE_COOKIE, value: "es", url: baseURL ?? "" }]);
}

async function expectSpanishPage(page: Page, title: string): Promise<void> {
  await expect(page).toHaveTitle(title);
  await expect(page.locator("html")).toHaveAttribute("lang", "es");
  await expect(page.locator("[lang=en] h1")).toHaveCount(0);
  // A Spanish label is longer than the English one it stands for, so the page has to have room for it.
  const overflow = await page.evaluate(
    () => document.documentElement.scrollWidth - document.documentElement.clientWidth,
  );
  expect(overflow).toBeLessThanOrEqual(0);
}

/** The row is a table row on a wide screen and a link on a narrow one; only one of the two is shown. */
async function openRowOf(page: Page, name: string): Promise<void> {
  await page
    .getByRole("main")
    .getByText(name, { exact: true })
    .filter({ visible: true })
    .first()
    .click();
}

for (const [device, viewport] of [
  ["a desktop", VIEWPORT_DESKTOP],
  ["a phone", VIEWPORT_MOBILE],
] as const) {
  test.describe(`BackOffice - banks and bank accounts in Spanish on ${device}`, () => {
    test.use({ viewport });

    test.beforeEach(async ({ page, baseURL }) => {
      await withPreferencesOfItsOwn(page.context());
      await chooseSpanish(page, baseURL);
    });

    test("a bank is read and edited from the list", async ({ page }) => {
      await mockBanksApi(page, { list: "happy", get: "happy", update: "happy" });
      await page.goto("/backoffice/banks");

      await expect(page.getByRole("heading", { level: 1 })).toHaveText("Bancos");
      await expect(page.getByRole("link", { name: "Nuevo banco" })).toBeVisible();
      await expectSpanishPage(page, "Bancos");

      await openRowOf(page, SAMPLE_BANK_A.name);
      await expect(page).toHaveURL(new RegExp(`/backoffice/banks/${SAMPLE_BANK_A.id}$`));
      await expect(page.getByTestId("banks-detail__name")).toHaveText(SAMPLE_BANK_A.name);
      await expect(page.getByTestId("banks-detail__edit-button")).toHaveText("Editar");
      await expectSpanishPage(page, "Detalle del banco");

      await page.getByTestId("banks-detail__edit-button").click();
      await expect(page).toHaveURL(new RegExp(`/backoffice/banks/${SAMPLE_BANK_A.id}/edit$`));
      await expect(page.getByRole("heading", { level: 1 })).toHaveText("Editar banco");
      await expect(page.getByTestId("bank-form")).toHaveAttribute("data-hydrated", "true");
      await expectSpanishPage(page, "Editar banco");

      await page.getByLabel("Nombre").fill("");
      await page.getByTestId("bank-form__submit").click();
      await expect(page.getByText("El nombre es obligatorio.")).toBeVisible();

      await page.getByLabel("Nombre").fill("Acme Ahorros");
      await expect(page.getByTestId("bank-form__submit")).toHaveText("Guardar cambios");
      await page.getByTestId("bank-form__submit").click();
      await expect(page.getByText("Cambios guardados")).toBeVisible();
    });

    test("a rule the API refuses is read in Spanish on its own field", async ({ page }) => {
      await mockBanksApi(page, { list: "happy" });
      await page.route(
        (url) => url.pathname.endsWith("/api/v1/backoffice/banks"),
        async (route) => {
          if (route.request().method() !== "POST") {
            await route.fallback();
            return;
          }
          await route.fulfill({
            status: 422,
            contentType: "application/problem+json",
            headers: { "Content-Language": "es", "X-Correlation-Id": "01H-refused" },
            body: JSON.stringify({
              type: "validation-failed",
              title: "Los datos no son válidos.",
              status: 422,
              instance: "01H-refused",
              "correlation-id": "01H-refused",
              violations: [
                { field: "name", message: "Ya existe un banco con ese nombre.", code: "taken" },
              ],
            }),
          });
        },
      );
      await page.goto("/backoffice/banks/new");
      await expect(page.getByTestId("bank-form")).toHaveAttribute("data-hydrated", "true");
      await page.getByTestId("bank-form__name").fill("Acme Ahorros");
      await page.getByTestId("bank-form__short-name").fill("ACME");
      await page.getByTestId("bank-form__submit").click();

      const refused = page.getByText("Ya existe un banco con ese nombre.");
      await expect(refused).toBeVisible();
      await expect(page.getByTestId("bank-form__name")).toHaveAttribute("aria-invalid", "true");
      await expect(page.getByTestId("bank-form__mutation-error")).toHaveCount(0);
      expect(await refused.evaluate((node) => node.closest("[lang]")?.getAttribute("lang"))).toBe(
        "es",
      );
      await expectSpanishPage(page, "Nuevo banco");
    });

    test("the accounts of a bank stay inside the page, each column clear of the next", async ({
      page,
    }) => {
      await mockBankAccountsApi(page, { list: "happy" });
      await page.goto(`/backoffice/banks/${SAMPLE_BANK_ID}/accounts`);

      const row = page.getByTestId(`bank-accounts-table__row-${ACTIVE_ACCOUNT.id}`);
      await expect(row).toContainText(ACTIVE_ACCOUNT.holderName);
      await expect(page.getByRole("heading", { level: 1 })).toHaveText("Cuentas asociadas");
      const spilled = await row
        .locator("td")
        .evaluateAll((cells) => cells.map((cell) => cell.scrollWidth - cell.clientWidth));
      expect(spilled.filter((width) => width > 0)).toEqual([]);
      const overflow = await page.evaluate(
        () => document.documentElement.scrollWidth - document.documentElement.clientWidth,
      );
      expect(overflow).toBeLessThanOrEqual(0);
    });

    test("a bank account is read and edited from the list", async ({ page }) => {
      await mockBankAccountsListApi(page);
      await page.goto("/backoffice/bank-accounts");

      await expect(page.getByRole("heading", { level: 1 })).toHaveText("Cuentas bancarias");
      await expectSpanishPage(page, "Cuentas bancarias");

      await openRowOf(page, ACME_CHECKING.holderName);
      await expect(page).toHaveURL(new RegExp(`/backoffice/bank-accounts/${ACME_CHECKING.id}$`));
      await expect(page.getByTestId("bank-accounts-detail__status")).toHaveText("Activa");
      await expectSpanishPage(page, "Detalle de la cuenta bancaria");

      await page.getByTestId("bank-accounts-detail__edit-button").click();
      await expect(page).toHaveURL(
        new RegExp(`/backoffice/bank-accounts/${ACME_CHECKING.id}/edit$`),
      );
      await expect(page.getByLabel("Nombre del titular")).toHaveValue(ACME_CHECKING.holderName);
      await expect(page.getByTestId("bank-account-status__save")).toHaveText("Cambiar estado");
      await expectSpanishPage(page, "Editar cuenta bancaria");
    });
  });
}
