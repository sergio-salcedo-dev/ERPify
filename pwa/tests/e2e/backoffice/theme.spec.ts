import type { Page, Response } from "@playwright/test";
import { test, expect } from "../fixtures/authenticatedTest";
import { VIEWPORT_DESKTOP, VIEWPORT_MOBILE } from "../constants";

const PREFERENCES_PATH = "/api/v1/me/preferences";

// A signed-in person's theme is stored by the API and applied on load, and every worker signs in
// as the same seeded user, so the tests of this file share one stored theme. Within this file
// they run one at a time, in file order; each starts by putting that theme back to `system` and
// puts it back again when it ends, so no other spec inherits a theme from here. Nothing stops a
// spec in another file from running beside these, which is why none of them may write the theme.
test.describe.configure({ mode: "default" });

async function storeSystemTheme(page: Page): Promise<void> {
  const reset = await page.request.put(PREFERENCES_PATH, { data: { theme: "system" } });
  expect(reset.status(), `resetting the stored theme: ${await reset.text()}`).toBe(200);
}

async function openBackofficeOnTheSystemTheme(page: Page): Promise<void> {
  await storeSystemTheme(page);
  await page.goto("/backoffice");
}

async function storedTheme(page: Page): Promise<unknown> {
  const response = await page.request.get(PREFERENCES_PATH);
  return (await response.json()).data.theme;
}

/**
 * Resolves with the answer to the write that stores `dark`, and fails on a refusal with what the
 * API said. A reload before that answer would read the previous theme.
 */
async function darkThemeStored(page: Page): Promise<void> {
  const response: Response = await page.waitForResponse(
    (candidate) =>
      candidate.url().endsWith(PREFERENCES_PATH) &&
      candidate.request().method() === "PUT" &&
      candidate.request().postDataJSON()?.theme === "dark",
  );
  expect(response.status(), `storing the dark theme: ${await response.text()}`).toBe(200);
}

test.afterEach(async ({ page }) => {
  await storeSystemTheme(page);
});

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

    const stored = darkThemeStored(page);
    await toggle.click(); // system → light
    await expect(html).not.toHaveClass(/\bdark\b/);

    await toggle.click(); // light → dark
    await expect(html).toHaveClass(/\bdark\b/);
    // Not left in flight: a write landing after this test would become the next one's stored theme.
    await stored;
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
