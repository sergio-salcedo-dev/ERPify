import { request } from "@playwright/test";
import { test, expect, type APIRequestContext } from "../fixtures/authenticatedTest";
import { E2E_USER_PASSWORD, VIEWPORT_DESKTOP } from "../constants";
import { apiBaseURL } from "../fixtures/api";
import { admitMember } from "../helpers/admittedMember";

/**
 * An administrator takes a member out of the organization with the keyboard alone, over the real API: every step of
 * the act is reached by tabbing to it, and the person's page is then a 404. What it leaves in the database is the API
 * suite's to prove. The target is minted per run, since the act cannot be undone, and it has accepted its invitation: a
 * pending one is withdrawn and not removed.
 */
const COLD_ROUTE_TIMEOUT_MS = 30_000;

interface UserRow {
  id: string;
  email: string;
}

test.describe("BackOffice - Remove a user from the organization (real API)", () => {
  test.use({ viewport: VIEWPORT_DESKTOP });

  let api: APIRequestContext;

  test.beforeAll(async ({ workerStorageState }) => {
    api = await request.newContext({
      baseURL: apiBaseURL(),
      ignoreHTTPSErrors: true,
      storageState: workerStorageState,
    });
  });

  test.afterAll(async () => {
    await api.dispose();
  });

  test("an admin removes a member from the keyboard", async ({ browser, page }, testInfo) => {
    const email = `remove-e2e-${testInfo.parallelIndex}-${Date.now()}@erpify.test`;
    await admitMember(browser, api, email);
    const list = await api.get(
      "/api/v1/backoffice/users" +
        `?filters[0][field]=email&filters[0][operator]=contains&filters[0][value]=${encodeURIComponent(
          email,
        )}&sort=email&limit=25`,
    );
    const target = ((await list.json()) as { data: UserRow[] }).data.find(
      (row) => row.email === email,
    );
    if (!target)
      throw new Error(`Disposable e2e identity ${email} not found after it was admitted.`);

    await page.goto(`/backoffice/users/${target.id}`);
    await expect(page.getByTestId("users-detail")).toHaveAttribute("data-state", "ready", {
      timeout: COLD_ROUTE_TIMEOUT_MS,
    });

    const tabTo = async (testId: string): Promise<void> => {
      const wanted = page.getByTestId(testId);
      await expect(wanted).toBeVisible();
      for (let presses = 0; presses < 80; presses += 1) {
        if (await wanted.evaluate((element) => element === document.activeElement)) return;
        await page.keyboard.press("Tab");
      }
      throw new Error(`${testId} is out of the keyboard's reach.`);
    };

    await tabTo("user-remove__trigger");
    await page.keyboard.press("Enter");
    await tabTo("user-remove__confirm-input");
    await page.keyboard.type(email);
    await tabTo("user-remove__confirm");
    await page.keyboard.press("Enter");
    await tabTo("user-remove-proof__password");
    await page.keyboard.type(E2E_USER_PASSWORD);
    await page.keyboard.press("Enter");

    await expect(page).toHaveURL(/\/backoffice\/users$/);
    await page.goto(`/backoffice/users/${target.id}`);
    await expect(page.getByTestId("users-detail__not-found")).toBeVisible({
      timeout: COLD_ROUTE_TIMEOUT_MS,
    });
  });
});
