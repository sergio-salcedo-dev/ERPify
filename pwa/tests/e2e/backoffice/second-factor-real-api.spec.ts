import { request, expect, type APIRequestContext, type Browser, type Page } from "@playwright/test";
import { test } from "../fixtures/authenticatedTest";
import {
  E2E_TOTP_USER_EMAIL,
  E2E_TOTP_USER_PASSWORD,
  E2E_USER_PASSWORD,
  VIEWPORT_DESKTOP,
} from "../constants";
import { apiBaseURL } from "../fixtures/api";
import { ensureLiveRecoverySecret } from "../fixtures/recovery-secret-api";
import { freshTotpCode, totpCode, totpStep } from "../helpers/totp";

/**
 * Real-API E2E for optional two-step verification, through the UI only: the dedicated identity enrols from its
 * profile (the code computed here from the secret the page shows, as an authenticator would), sees its recovery
 * codes once, signs in with an app code and with a recovery code, and turns the factor off; then an administrator
 * resets that identity's factor from the user detail page.
 *
 * Needs the full stack (`make docker.up.wait`). It runs as its OWN seeded administrator (`E2E_TOTP_USER_*`), never
 * the shared per-worker one: with a factor on, a password-only sign-in is refused, and confirming the factor ends
 * every other session of the account. A factor a failed run left behind is reset through the administrative route
 * by the shared administrator before anything starts, so every run starts from "off". Serial: each test leaves the
 * state the next one reads. Skipped on `--repeat-each` repetitions and never retried: its spend on the shared
 * administrator's proof budget is in the ledger of `recovery-readiness-real-api.spec.ts`.
 */
// No retry: the setup below may not run twice, and a retry that skips would turn a failure into a pass.
test.describe.configure({ mode: "serial", retries: 0 });

const USERS_PATH = "/api/v1/backoffice/users";

async function anonymousApi(): Promise<APIRequestContext> {
  return request.newContext({
    baseURL: apiBaseURL(),
    ignoreHTTPSErrors: true,
    storageState: { cookies: [], origins: [] },
  });
}

/** Signs the API context in with the password alone; answers the status the login gave. */
async function passwordLogin(api: APIRequestContext): Promise<number> {
  const response = await api.post("/api/v1/backoffice/login", {
    data: { email: E2E_TOTP_USER_EMAIL, password: E2E_TOTP_USER_PASSWORD },
    headers: { "Content-Type": "application/json", Origin: apiBaseURL() },
  });
  return response.status();
}

async function totpUserId(admin: APIRequestContext): Promise<string> {
  const response = await admin.get(
    `${USERS_PATH}?filters[0][field]=email&filters[0][operator]=eq` +
      `&filters[0][value]=${encodeURIComponent(E2E_TOTP_USER_EMAIL)}&limit=25`,
  );
  expect(response.ok()).toBe(true);
  const { data } = (await response.json()) as { data: { id: string; email: string }[] };
  const row = data.find((candidate) => candidate.email === E2E_TOTP_USER_EMAIL);
  if (!row)
    throw new Error(`${E2E_TOTP_USER_EMAIL} is not seeded — run it through \`make pwa.test.e2e\``);
  return row.id;
}

/** Leaves the identity with no factor, whatever a failed run left: the administrative reset, confirmed if locked. */
async function resetAnyFactor(admin: APIRequestContext, id: string): Promise<void> {
  const detail = await admin.get(`${USERS_PATH}/${id}`);
  const { data } = (await detail.json()) as { data: { secondFactorEnabled?: boolean } };
  if (!data.secondFactorEnabled) return;
  const reset = await admin.post(`${USERS_PATH}/${id}/second-factor/reset`, {
    data: { currentPassword: E2E_USER_PASSWORD, confirmLockedFactor: true },
    headers: { "Content-Type": "application/json" },
  });
  expect(reset.status()).toBe(204);
}

async function signInThroughTheForm(page: Page): Promise<void> {
  await page.goto("/login");
  await page.getByTestId("login-form__email").fill(E2E_TOTP_USER_EMAIL);
  await page.getByTestId("login-form__password").fill(E2E_TOTP_USER_PASSWORD);
  await page.getByTestId("login-form__submit").click();
}

async function freshPage(browser: Browser): Promise<Page> {
  const context = await browser.newContext({
    viewport: VIEWPORT_DESKTOP,
    ignoreHTTPSErrors: true,
    storageState: { cookies: [], origins: [] },
  });
  return context.newPage();
}

test.describe("BackOffice - Two-step verification (real API)", () => {
  let secret = "";
  let confirmedStep = 0;
  let recoveryCodes: string[] = [];
  let userId = "";

  test.beforeAll(async ({ workerStorageState }, testInfo) => {
    // A repetition would spend the shared administrator's password-proof budget again (the reset) and
    // race the first run's sign-ins on the one identity whose factor this file turns on and off.
    testInfo.skip(
      testInfo.repeatEachIndex > 0,
      "each run spends up to two of the shared administrator's password proofs (10 per 15 minutes) and turns one identity's factor on and off, so a repetition would spend the budget again and race the first run on that identity",
    );
    const admin = await request.newContext({
      baseURL: apiBaseURL(),
      ignoreHTTPSErrors: true,
      storageState: workerStorageState,
    });
    userId = await totpUserId(admin);
    await resetAnyFactor(admin, userId);
    await admin.dispose();

    // An administrator without a recovery secret meets the enrolment gate instead of the profile; minting one needs
    // only the password while no factor is on.
    const self = await anonymousApi();
    expect(await passwordLogin(self)).toBe(204);
    await ensureLiveRecoverySecret(self, E2E_TOTP_USER_PASSWORD);
    await self.post("/api/v1/sessions/revoke-current", { headers: { Origin: apiBaseURL() } });
    await self.dispose();
  });

  test("enrols from the profile and shows the recovery codes once", async ({ browser }) => {
    const page = await freshPage(browser);
    await signInThroughTheForm(page);
    await page.waitForURL("**/backoffice**");

    await page.goto("/backoffice/profile");
    await expect(page.getByTestId("second-factor__state")).toHaveText("Off");
    await page.getByTestId("second-factor__enable").click();
    await page.getByTestId("second-factor__enrol-password").fill(E2E_TOTP_USER_PASSWORD);
    await page.getByTestId("second-factor__enrol-confirm").click();

    secret = ((await page.getByTestId("second-factor__secret").textContent()) ?? "").trim();
    expect(secret).toMatch(/^[A-Z2-7]+=*$/u);
    await expect(page.getByTestId("second-factor__uri")).toContainText("otpauth://totp/");

    confirmedStep = totpStep();
    await page.getByTestId("second-factor__confirm-code").fill(totpCode(secret, confirmedStep));
    await page.getByTestId("second-factor__confirm-submit").click();

    const list = page.getByTestId("second-factor__codes-list");
    await expect(list.locator("li")).toHaveCount(10);
    recoveryCodes = (await list.locator("li").allTextContents()).map((code) => code.trim());
    await expect(page.getByTestId("second-factor__secret")).toHaveCount(0);

    await page.getByTestId("second-factor__codes-acknowledge").click();
    await expect(page.getByTestId("second-factor__codes")).toHaveCount(0);
    await expect(page.getByTestId("second-factor__state")).toHaveText("On");
    await page.context().close();
  });

  test("signs in with a recovery code, and refuses one already spent", async ({ browser }) => {
    const page = await freshPage(browser);
    await signInThroughTheForm(page);

    await expect(page.getByTestId("login-form__second-step")).toBeVisible();
    await page.getByTestId("login-form__code").fill(recoveryCodes[0]);
    await page.getByTestId("login-form__code-submit").click();
    await page.waitForURL("**/backoffice**");
    await page.context().close();

    const again = await freshPage(browser);
    await signInThroughTheForm(again);
    await again.getByTestId("login-form__code").fill(recoveryCodes[0]);
    await again.getByTestId("login-form__code-submit").click();
    await expect(again.getByTestId("login-form__code-refused")).toBeVisible();
    await again.context().close();
  });

  test("signs in with an authenticator code and turns the factor off with a recovery code", async ({
    browser,
  }) => {
    test.setTimeout(120_000);
    const page = await freshPage(browser);
    await signInThroughTheForm(page);

    // The confirmation spent its step: a sign-in needs the next one.
    const { code } = await freshTotpCode(secret, confirmedStep);
    await page.getByTestId("login-form__code").fill(code);
    await page.getByTestId("login-form__code-submit").click();
    await page.waitForURL("**/backoffice**");

    await page.goto("/backoffice/profile");
    await expect(page.getByTestId("second-factor__state")).toHaveText("On");
    await page.getByTestId("second-factor__disable").click();
    await page.getByTestId("second-factor__disable-password").fill(E2E_TOTP_USER_PASSWORD);
    await page.getByTestId("second-factor__disable-code").fill(recoveryCodes[1]);
    await page.getByTestId("second-factor__disable-confirm").click();

    await expect(page.getByTestId("second-factor__state")).toHaveText("Off");
    await expect(page.getByTestId("second-factor__enable")).toBeVisible();
    await page.context().close();

    // Back to the password alone.
    const api = await anonymousApi();
    expect(await passwordLogin(api)).toBe(204);
    await api.dispose();
  });

  test("an administrator resets the factor from the user detail page", async ({ page }) => {
    // Enrol through the API as the identity itself, computing the code as an authenticator would.
    const self = await anonymousApi();
    expect(await passwordLogin(self)).toBe(204);
    const enrol = await self.post("/api/v1/me/second-factor/totp", {
      data: { currentPassword: E2E_TOTP_USER_PASSWORD },
      headers: { "Content-Type": "application/json" },
    });
    expect(enrol.status()).toBe(201);
    const { data } = (await enrol.json()) as { data: { secret: string } };
    const confirm = await self.post("/api/v1/me/second-factor/totp/confirm", {
      data: { code: totpCode(data.secret) },
      headers: { "Content-Type": "application/json" },
    });
    expect(confirm.status()).toBe(200);
    await self.dispose();

    await page.setViewportSize(VIEWPORT_DESKTOP);
    await page.goto(`/backoffice/users/${userId}`);
    await page.getByTestId("user-second-factor__reset").click();
    await page.getByTestId("user-second-factor-proof__password").fill(E2E_USER_PASSWORD);
    await page.getByTestId("user-second-factor-proof__confirm").click();

    // The detail is re-read: no enabled factor, so the action is gone.
    await expect(page.getByTestId("users-detail__email")).toBeVisible();
    await expect(page.getByTestId("user-second-factor")).toHaveCount(0);

    const api = await anonymousApi();
    expect(await passwordLogin(api)).toBe(204);
    await api.dispose();
  });
});
