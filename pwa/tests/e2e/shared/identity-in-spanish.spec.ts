import { expect, test as anonymous, type Page } from "@playwright/test";
import { VIEWPORT_MOBILE } from "../constants";
import { test } from "../fixtures/authenticatedTest";
import { withPreferencesOfItsOwn } from "../fixtures/preferences";

const SPANISH = { name: "erpify-locale", value: "es" };

/**
 * The page answers in Spanish, and nothing in its content still declares itself English: that declaration is
 * what a surface carries for as long as its copy is English.
 */
async function expectSpanishPage(page: Page, heading: string): Promise<void> {
  await expect(page.locator("html")).toHaveAttribute("lang", "es");
  await expect(page.getByRole("heading", { level: 1 })).toHaveText(heading);
  await expect(page.locator('main [lang="en"]')).toHaveCount(0);
}

async function expectNoSidewaysScroll(page: Page): Promise<void> {
  const overflow = await page.evaluate(
    () => document.documentElement.scrollWidth - document.documentElement.clientWidth,
  );
  expect(overflow).toBeLessThanOrEqual(0);
}

anonymous.describe("Credential screens in Spanish", () => {
  anonymous.use({ storageState: { cookies: [], origins: [] } });

  anonymous.beforeEach(async ({ context, baseURL }) => {
    await context.addCookies([{ ...SPANISH, url: baseURL }]);
  });

  anonymous("sign-in names both ways back in, and each leads there", async ({ page }) => {
    await page.goto("/login");
    await page.getByRole("link", { name: "¿Has olvidado tu contraseña?" }).click();
    await expect(page).toHaveURL(/\/forgot-password$/);
    await expectSpanishPage(page, "Restablece tu contraseña");

    await page.goto("/login");
    await page.getByRole("link", { name: "Usar un secreto de recuperación" }).click();
    await expect(page).toHaveURL(/\/recovery$/);
    await expectSpanishPage(page, "Usa tu secreto de recuperación");
  });

  anonymous("a dead reset link offers a new one", async ({ page }) => {
    await page.goto("/reset-password");
    await expect(page.locator('main [lang="en"]')).toHaveCount(0);
    await page.getByRole("link", { name: /^Solicitar un enlace nuevo/ }).click();
    await expect(page).toHaveURL(/\/forgot-password$/);
  });
});

test.describe("Identity and audit pages in Spanish", () => {
  test.beforeEach(async ({ context, baseURL }) => {
    await withPreferencesOfItsOwn(context);
    await context.addCookies([{ ...SPANISH, url: baseURL }]);
  });

  for (const { path, heading } of [
    { path: "/backoffice/users", heading: "Usuarios" },
    { path: "/backoffice/users/invite", heading: "Invitar a un usuario" },
    { path: "/backoffice/profile", heading: "Mi perfil" },
  ]) {
    test(`${path} speaks Spanish and fits a phone`, async ({ page }) => {
      await page.setViewportSize(VIEWPORT_MOBILE);
      await page.goto(path);
      await expectSpanishPage(page, heading);
      await expectNoSidewaysScroll(page);
    });
  }

  // An action the catalogue does not name is spelled out from its token and declares itself English, so the
  // rows of a shared stack may hold some; the page around them may not.
  test("the audit trail speaks Spanish around its records", async ({ page }) => {
    await page.setViewportSize(VIEWPORT_MOBILE);
    await page.goto("/backoffice/audit");
    await expect(page.getByRole("heading", { level: 1 })).toHaveText("Auditoría");
    await expect(page.locator('main [lang="en"]:not(tbody *)')).toHaveCount(0);
    await expect(page.getByRole("columnheader", { name: "Recurso" })).toBeVisible();
    await expectNoSidewaysScroll(page);
  });
});
