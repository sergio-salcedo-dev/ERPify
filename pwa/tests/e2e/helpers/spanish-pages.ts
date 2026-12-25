import { expect, type Locator, type Page } from "@playwright/test";

/** The cookie the server resolves a request's language from. */
export const SPANISH = { name: "erpify-locale", value: "es" };

/**
 * The page answers in Spanish, and nothing in its content still declares itself English: that declaration is
 * what a surface carries for as long as its copy is English.
 */
export async function expectSpanishPage(
  page: Page,
  heading: string,
  loaded: Locator,
): Promise<void> {
  await expect(page.locator("html")).toHaveAttribute("lang", "es");
  await expect(page.getByRole("heading", { level: 1 })).toHaveText(heading);
  // A count of zero is also what a skeleton answers, so the content comes first.
  await expect(loaded).toBeVisible();
  await expect(page.locator('main [lang="en"]')).toHaveCount(0);
}

/** Polled: right after a resize the page still holds the layout of the previous width for a moment. */
export async function expectNoSidewaysScroll(page: Page): Promise<void> {
  await expect
    .poll(() =>
      page.evaluate(
        () => document.documentElement.scrollWidth - document.documentElement.clientWidth,
      ),
    )
    .toBeLessThanOrEqual(0);
}
