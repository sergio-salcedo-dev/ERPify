import type { Page, Response } from "@playwright/test";
import { test, expect } from "../fixtures/authenticatedTest";
import { VIEWPORT_DESKTOP, VIEWPORT_MOBILE } from "../constants";
import { apiBaseURL } from "../fixtures/api";

const PREFERENCES_PATH = "/api/v1/me/preferences";

// A signed-in person's theme is stored by the API and applied on load, and every worker signs in
// as the same seeded user. These tests therefore share one stored theme: they run one at a time,
// in file order, and each starts by putting that theme back to `system`.
test.describe.configure({ mode: "default" });

async function openBackofficeOnTheSystemTheme(page: Page): Promise<void> {
  const reset = await page.request.put(PREFERENCES_PATH, {
    data: { theme: "system" },
    headers: { Origin: apiBaseURL() },
  });
  expect(reset.status()).toBe(200);
  await page.goto("/backoffice");
}

async function storedTheme(page: Page): Promise<unknown> {
  const response = await page.request.get(PREFERENCES_PATH);
  return (await response.json()).data.theme;
}

/** Resolves once the API has stored `dark` — a reload before that would read the previous theme. */
function darkThemeStored(page: Page): Promise<Response> {
  return page.waitForResponse(
    (response) =>
      response.url().endsWith(PREFERENCES_PATH) &&
      response.request().method() === "PUT" &&
      response.request().postDataJSON()?.theme === "dark" &&
      response.ok(),
  );
}

test.describe("BackOffice - Theme toggle", () => {
  // Pin the emulated colour scheme so the `system` default resolves the same
  // on every host/CI runner instead of inheriting ambient preferences.
  test.use({ viewport: VIEWPORT_DESKTOP, colorScheme: "light" });

  test.beforeEach(async ({ page }) => {
    await openBackofficeOnTheSystemTheme(page);
  });

  test("toggling applies the `.dark` class on <html>", async ({ page }) => {
    const html = page.locator("html");
    const toggle = page.getByTestId("bo-layout__topbar-theme");

    await expect(toggle).toBeEnabled();
    // The default theme is system and the emulated colour scheme is pinned to
    // light, so the resolved state starts without `.dark`. Cycle system → light → dark.
    await expect(html).not.toHaveClass(/\bdark\b/);

    await toggle.click(); // system → light
    await expect(html).not.toHaveClass(/\bdark\b/);

    await toggle.click(); // light → dark
    await expect(html).toHaveClass(/\bdark\b/);
  });

  test("persists the explicit dark choice across reload", async ({ page }) => {
    const html = page.locator("html");
    const toggle = page.getByTestId("bo-layout__topbar-theme");

    const stored = darkThemeStored(page);
    await toggle.click(); // system → light
    await toggle.click(); // light → dark
    await expect(html).toHaveClass(/\bdark\b/);

    await stored;
    await page.reload();
    await expect(html).toHaveClass(/\bdark\b/);
    // The cache alone would paint dark for an instant; the account holding it is what persists.
    expect(await storedTheme(page)).toBe("dark");
  });
});

test.describe("BackOffice - Theme toggle (mobile header)", () => {
  test.use({ viewport: VIEWPORT_MOBILE, colorScheme: "light" });

  test.beforeEach(async ({ page }) => {
    await openBackofficeOnTheSystemTheme(page);
  });

  test("mobile header toggle applies and persists the dark theme", async ({ page }) => {
    const html = page.locator("html");
    const toggle = page.getByTestId("bo-layout__header-mobile-theme");

    await expect(toggle).toBeVisible();
    const stored = darkThemeStored(page);
    await toggle.click(); // system → light
    await toggle.click(); // light → dark
    await expect(html).toHaveClass(/\bdark\b/);

    await stored;
    await page.reload();
    await expect(html).toHaveClass(/\bdark\b/);
    // The cache alone would paint dark for an instant; the account holding it is what persists.
    expect(await storedTheme(page)).toBe("dark");
  });
});
