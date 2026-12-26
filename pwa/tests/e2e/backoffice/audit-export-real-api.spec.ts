import { readFile } from "node:fs/promises";
import { test, expect } from "../fixtures/authenticatedTest";
import { VIEWPORT_MOBILE } from "../constants";

const HEADER =
  "id,occurredOn,level,action,actorType,actorId,correlationId,resourceType,resourceId,actorErased,resourceErased";

/**
 * The one leg no other lane has: a real browser taking the file the live API streams, through its declared length, a
 * `blob:` link under the page's CSP and the name the server gave it. Opening the screen is itself a recorded read, so
 * the filter always matches at least one row.
 */
test.describe("BackOffice - Audit export (real API)", () => {
  test.use({ viewport: VIEWPORT_MOBILE });

  test("downloads the filtered entries by keyboard", async ({ page }) => {
    await page.goto("/backoffice/audit?action=AUDIT_TRAIL_READ");
    await expect(page.locator('[data-testid^="audit-timeline__row-"]').first()).toBeVisible({
      timeout: 15_000,
    });

    const exportButton = page.getByRole("button", { name: "Export CSV" });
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
    expect(lines[0]).toBe(`\uFEFF${HEADER}`);
    expect(lines.length).toBeGreaterThan(2);
    for (const line of lines.slice(1, -1)) {
      expect(line).toContain(",security,AUDIT_TRAIL_READ,");
    }
  });
});
