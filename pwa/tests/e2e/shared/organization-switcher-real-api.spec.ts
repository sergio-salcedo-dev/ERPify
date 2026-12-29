import { expect, request, test, type BrowserContext, type Page } from "@playwright/test";
import {
  E2E_CHOOSER_USER_EMAIL,
  E2E_CHOOSER_USER_PASSWORD,
  E2E_SECOND_ORGANIZATION_NAME,
  E2E_TWO_ORGS_USER_EMAIL,
  E2E_TWO_ORGS_USER_PASSWORD,
  E2E_USER_EMAIL,
  E2E_USER_PASSWORD,
  VIEWPORT_DESKTOP,
} from "../constants";
import { apiBaseURL } from "../fixtures/api";
import { ensureLiveRecoverySecret } from "../fixtures/recovery-secret-api";
import { logoutViaSidebarDesktop } from "../helpers/backoffice-nav";

/**
 * The switcher against the live API: that the server and the page agree on what a change of organization ends, which
 * the suite that plays the server can only assume. Each test signs in for itself, because a switch ends its session.
 */
test.use({ storageState: { cookies: [], origins: [] }, viewport: VIEWPORT_DESKTOP });
// One person, whose last organization is where the next sign-in opens.
test.describe.configure({ mode: "serial" });

const TOPBAR = "organization-control__topbar";
const BANKS = "/backoffice/banks";
const SECOND = E2E_SECOND_ORGANIZATION_NAME;

interface WhoAmI {
  readonly memberships: readonly { readonly organizationName: string; readonly active: boolean }[];
  readonly chooseOrganization: boolean;
  readonly sessionTag: string;
}

/** With a recovery secret, without which an administrator is shown the step that creates one and no page. */
async function signIn(context: BrowserContext, email: string, password: string): Promise<WhoAmI> {
  const answer = await context.request.post(`${apiBaseURL()}/api/v1/backoffice/login`, {
    data: { email, password },
    headers: { Origin: apiBaseURL() },
  });
  expect(answer.status()).toBe(204);
  const me = (await (await context.request.get(`${apiBaseURL()}/api/v1/me`)).json()).data as WhoAmI;
  const tagged = await request.newContext({
    baseURL: apiBaseURL(),
    ignoreHTTPSErrors: true,
    storageState: await context.storageState(),
    extraHTTPHeaders: { "X-Session-Tag": me.sessionTag, Origin: apiBaseURL() },
  });
  await ensureLiveRecoverySecret(tagged, password);
  await tagged.dispose();

  return me;
}

/** The name of the first organization is the seed's to choose, so the page is asked for it. */
async function openInFirst(page: Page): Promise<string> {
  const me = await signIn(page.context(), E2E_TWO_ORGS_USER_EMAIL, E2E_TWO_ORGS_USER_PASSWORD);
  const first = me.memberships.find(
    ({ organizationName }) => organizationName !== SECOND,
  )?.organizationName;
  if (first === undefined) throw new Error("The person of two organizations is not seeded.");
  await page.goto("/backoffice");
  await expect(page.getByTestId(TOPBAR)).toBeVisible();
  if (!(await page.getByTestId(TOPBAR).textContent())?.includes(first)) {
    await choose(page, first);
    await expect(page.getByTestId(TOPBAR)).toContainText(first);
  }
  return first;
}

async function choose(page: Page, name: string): Promise<void> {
  await page.getByTestId(TOPBAR).click();
  await page.getByRole("dialog").getByRole("button", { name, exact: true }).click();
}

test("two tabs change together, and neither is taken to sign in", async ({ page, context }) => {
  const first = await openInFirst(page);
  const other = await context.newPage();
  const visited: string[] = [];
  for (const tab of [page, other]) {
    // The query may name a record of the organization that is left, so it is not kept.
    await tab.goto(`${BANKS}?actorId=0190`);
    await expect(tab.getByTestId(TOPBAR)).toContainText(first);
    await tab.evaluate(() => Object.assign(globalThis, { left: "behind" }));
    tab.on("framenavigated", (frame) => visited.push(new URL(frame.url()).pathname));
  }

  await choose(page, SECOND);

  await expect(page).toHaveURL(/\/backoffice$/);
  await expect(page.getByTestId(TOPBAR)).toContainText(SECOND);
  await expect(other.getByTestId(TOPBAR)).toContainText(SECOND);
  await expect(other).toHaveURL(/\/backoffice\/banks$/);
  expect(visited).not.toContain("/login");
  for (const tab of [page, other]) {
    expect(await tab.evaluate(() => "left" in globalThis)).toBe(false);
  }
});

test("a form somebody typed into is not discarded without asking", async ({ page }) => {
  const first = await openInFirst(page);
  await page.goto(`${BANKS}/new`);
  const name = page.getByTestId("bank-form__name");
  await name.fill("Banco sin guardar");

  await choose(page, SECOND);
  await expect(page.getByTestId("organization-switch__stay")).toBeFocused();
  await page.keyboard.press("Enter");
  await expect(page.getByRole("dialog")).toHaveCount(0);
  await expect(name).toHaveValue("Banco sin guardar");
  await expect(page.getByTestId(TOPBAR)).toContainText(first);

  await choose(page, SECOND);
  await page.getByTestId("organization-switch__discard").click();
  await expect(page.getByTestId(TOPBAR)).toContainText(SECOND);
});

test("a draft outlives the switch of another tab and a save the server refuses", async ({
  page,
  context,
}) => {
  await openInFirst(page);
  const other = await context.newPage();
  await other.goto(`${BANKS}/new`);
  const name = other.getByTestId("bank-form__name");
  await name.fill("Banco sin guardar");
  await other.getByTestId("bank-form__short-name").fill("BSG");

  await choose(page, SECOND);
  await expect(page.getByTestId(TOPBAR)).toContainText(SECOND);
  await expect(other.getByTestId("moved-session-notice")).toBeVisible();
  const refused = other.waitForResponse((response) => response.request().method() === "POST");
  await other.getByTestId("bank-form__submit").click();

  expect((await refused).status()).toBe(409);
  await expect(name).toHaveValue("Banco sin guardar");
  await other.getByTestId("moved-session-notice__reload").click();
  await expect(other.getByTestId(TOPBAR)).toContainText(SECOND);
});

test("a switch whose answer is lost ends at the sign-in page, which says why, and keeps the draft of another tab", async ({
  page,
  context,
  playwright,
}) => {
  await openInFirst(page);
  await page.goto(`${BANKS}?actorId=0190`);
  await expect(page.getByTestId(TOPBAR)).toBeVisible();
  const other = await context.newPage();
  await other.goto(`${BANKS}/new`);
  const name = other.getByTestId("bank-form__name");
  await name.fill("Banco sin guardar");
  await page.route("**/api/v1/sessions/switch-organization", async (route) => {
    // Sent from outside the browser, which therefore never gets the cookie of the new session.
    const { cookie = "" } = await route.request().allHeaders();
    const elsewhere = await playwright.request.newContext({ ignoreHTTPSErrors: true });
    const answer = await elsewhere.post(route.request().url(), {
      headers: { cookie, Origin: apiBaseURL() },
      data: route.request().postDataJSON(),
    });
    expect(answer.status()).toBe(204);
    await elsewhere.dispose();
    await route.abort("connectionreset");
  });

  await choose(page, SECOND);

  await expect(page).toHaveURL(/\/login\?next=%2Fbackoffice%2Fbanks&reason=access-unconfirmed$/);
  await expect(page.getByTestId("login-form__access-unconfirmed")).toBeVisible();

  await expect(other.getByTestId("moved-session-notice")).toBeVisible();
  await expect(name).toHaveValue("Banco sin guardar");
  await other.getByTestId("moved-session-notice__reload").click();
  await expect(other).toHaveURL(/\/login\?next=%2Fbackoffice%2Fbanks%2Fnew/);
});

test("a draft outlives a sign-out in another tab, and is saved for nobody who signs in after", async ({
  page,
  context,
}) => {
  await openInFirst(page);
  const other = await context.newPage();
  await other.goto(`${BANKS}/new`);
  const name = other.getByTestId("bank-form__name");
  await name.fill("Banco sin guardar");
  await other.getByTestId("bank-form__short-name").fill("BSG");
  const save = async (): Promise<number> => {
    const answer = other.waitForResponse((response) => response.request().method() === "POST");
    await other.getByTestId("bank-form__submit").click();
    return (await answer).status();
  };

  await logoutViaSidebarDesktop(page);
  await expect(page).toHaveURL("/");

  expect(await save()).toBe(401);
  await expect(other.getByTestId("moved-session-notice")).toBeVisible();
  await expect(name).toHaveValue("Banco sin guardar");

  await signIn(context, E2E_USER_EMAIL, E2E_USER_PASSWORD);
  expect(await save()).toBe(409);
  await expect(name).toHaveValue("Banco sin guardar");
  await expect(other).toHaveURL(/\/backoffice\/banks\/new$/);

  await context.clearCookies();
  await other.getByTestId("moved-session-notice__reload").click();
  await expect(other).toHaveURL(/\/login\?next=%2Fbackoffice%2Fbanks%2Fnew$/);
});

test("a page kept for its draft is still left by signing out on it", async ({ page, context }) => {
  await openInFirst(page);
  await page.goto(`${BANKS}/new`);
  await page.getByTestId("bank-form__name").fill("Banco sin guardar");
  await page.getByTestId("bank-form__short-name").fill("BSG");
  await context.clearCookies();
  await page.getByTestId("bank-form__submit").click();
  await expect(page.getByTestId("moved-session-notice")).toBeVisible();

  await logoutViaSidebarDesktop(page);

  await expect(page).toHaveURL("/");
});

test("a choice that is owed is asked, and answered goes on to the page asked for", async ({
  page,
}) => {
  const me = await signIn(page.context(), E2E_CHOOSER_USER_EMAIL, E2E_CHOOSER_USER_PASSWORD);
  // The seed asks once in a run, so a second attempt of this test finds the question already answered.
  test.skip(!me.chooseOrganization, "Already answered: the seed asks once in a run.");
  const signInAgain = async (): Promise<WhoAmI> => {
    await page.context().clearCookies();
    return signIn(page.context(), E2E_CHOOSER_USER_EMAIL, E2E_CHOOSER_USER_PASSWORD);
  };
  // Signing in is no answer, so the question comes back until there is one.
  expect((await signInAgain()).chooseOrganization).toBe(true);

  const asked: string[] = [];
  page.on("request", (sent) => {
    const { pathname } = new URL(sent.url());
    if (pathname.startsWith("/api/v1/")) asked.push(pathname);
  });

  await page.goto(`${BANKS}?after=0190`);
  await expect(page).toHaveURL(/\/choose-organization\?next=%2Fbackoffice%2Fbanks$/);
  await expect(page).toHaveTitle(/Choose organization/);
  await expect(page.getByRole("heading", { level: 1 })).toBeFocused();
  await page.waitForLoadState("networkidle");
  // Who the person is and how they read, which no organization owns.
  expect([...new Set(asked)].sort((a, b) => (a < b ? -1 : 1))).toEqual([
    "/api/v1/me",
    "/api/v1/me/preferences",
  ]);

  await page.getByRole("button", { name: SECOND, exact: true }).click();

  await expect(page).toHaveURL(/\/backoffice\/banks$/);
  await expect(page.getByTestId(TOPBAR)).toContainText(SECOND);
  await page.reload();
  await expect(page.getByTestId(TOPBAR)).toContainText(SECOND);
  const after = await signInAgain();
  expect(after.chooseOrganization).toBe(false);
  expect(after.memberships.find(({ active }) => active)?.organizationName).toBe(SECOND);
});
