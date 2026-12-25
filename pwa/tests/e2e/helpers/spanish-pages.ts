import { expect, type Locator, type Page } from "@playwright/test";
import { VIEWPORT_DESKTOP, VIEWPORT_MOBILE } from "../constants";

const VIEWPORT_TABLET = { width: 768, height: 1024 };
const EVERY_WIDTH = [VIEWPORT_MOBILE, VIEWPORT_TABLET, VIEWPORT_DESKTOP];

/** The cookie the server resolves a request's language from. */
export const SPANISH = { name: "erpify-locale", value: "es" };

/**
 * The page answers in Spanish, and nothing in its content still declares itself English: that declaration is
 * what a surface carries for as long as its copy is English. `names` selects what the page shows under the English
 * name it has in every language.
 */
export async function expectSpanishPage(
  page: Page,
  heading: string,
  loaded: Locator,
  names?: string,
): Promise<void> {
  await expect(page.locator("html")).toHaveAttribute("lang", "es");
  await expect(page.getByRole("heading", { level: 1 })).toHaveText(heading);
  // A count of zero is also what a skeleton answers, so the content comes first.
  await expect(loaded).toBeVisible();
  await expect(page.locator(`main [lang="en"]${names ? `:not(${names})` : ""}`)).toHaveCount(0);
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

/** No page of its own scrolls sideways, at any width; the widths are those the navigation changes at. */
export async function expectFitsEveryWidth(page: Page): Promise<void> {
  for (const viewport of EVERY_WIDTH) {
    await page.setViewportSize(viewport);
    await expect(page.getByRole("heading", { level: 1 })).toBeVisible();
    await expectNoSidewaysScroll(page);
  }
}
