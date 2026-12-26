import { readFile } from "node:fs/promises";
import { test, expect } from "../fixtures/authenticatedTest";
import { VIEWPORT_MOBILE } from "../constants";

const LOCALE_COOKIE = "erpify-locale";
const COLUMNS = [
  "occurredOn",
  "level",
  "action",
  "actorType",
  "actorId",
  "correlationId",
  "resourceType",
  "resourceId",
  "actorErased",
  "resourceErased",
];

/**
 * The one leg no other lane has: a real browser taking the file the live API streams, through its declared length, a
 * `blob:` link under the page's CSP and the name the server gave it. Opening the screen is itself a recorded read, so
 * the filter always matches at least one row.
 */
test.describe("BackOffice - Audit export (real API)", () => {
  test.use({ viewport: VIEWPORT_MOBILE });

  for (const { language, button, separator } of [
    { language: "en", button: "Export CSV", separator: "," },
    { language: "es", button: "Exportar CSV", separator: ";" },
  ]) {
    test(`downloads the filtered entries by keyboard (${language})`, async ({ page, baseURL }) => {
      await page
        .context()
        .addCookies([{ name: LOCALE_COOKIE, value: language, url: baseURL ?? "" }]);
      await page.goto("/backoffice/audit?action=AUDIT_TRAIL_READ");
      await expect(page.locator('[data-testid^="audit-timeline__row-"]').first()).toBeVisible({
        timeout: 15_000,
      });

      const exportButton = page.getByRole("button", { name: button });
      await exportButton.focus();
      const downloading = page.waitForEvent("download");
      await page.keyboard.press("Enter");
      const download = await downloading;

      expect(download.suggestedFilename()).toMatch(/^audit-trail-\d{4}-\d{2}-\d{2}\.csv$/);
      await expect(page.getByTestId("audit-export__done")).toContainText(
        download.suggestedFilename(),
      );
      await expect(exportButton).toBeFocused();

      const lines = (await readFile(await download.path(), "utf8")).split("\r\n");
      expect(lines[0]).toBe(`\uFEFF${COLUMNS.join(separator)}`);
      expect(lines.length).toBeGreaterThan(2);
      for (const line of lines.slice(1, -1)) {
        expect(line).toContain(["", "security", "AUDIT_TRAIL_READ", ""].join(separator));
      }
    });
  }
});
