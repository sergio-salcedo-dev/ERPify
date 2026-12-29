import { expect, test, type BrowserContext, type Page } from "@playwright/test";
import { VIEWPORT_DESKTOP } from "../constants";
import { OrganizationsApi } from "../fixtures/organizations-api";
import { expectNoSidewaysScroll } from "../helpers/spanish-pages";

/**
 * A person of several organizations, against a server played by the test: what a browser does with the document, its
 * focus and its other tabs is what the unit suite cannot see.
 */
test.use({ storageState: { cookies: [], origins: [] }, viewport: VIEWPORT_DESKTOP });

const TOPBAR = "organization-control__topbar";
const BANKS = "/backoffice/banks";
const LONG = `Construcciones y Pavimentos ${"del Noroeste ".repeat(8)}S. A.`;

async function serve(
  context: BrowserContext,
  names: readonly string[],
  options?: { owesChoice?: boolean },
): Promise<OrganizationsApi> {
  const api = new OrganizationsApi(names, options);
  await api.install(context);
  return api;
}

async function openBanks(page: Page, organization: string): Promise<void> {
  await page.goto(BANKS);
  await expect(page.getByTestId(TOPBAR)).toContainText(organization);
  await expect(bankOf(page, organization)).toBeVisible();
}

function bankOf(page: Page, organization: string) {
  return page.getByText(`Banco de ${organization}`).filter({ visible: true }).first();
}

async function choose(page: Page, name: string): Promise<void> {
  await page.getByTestId(TOPBAR).click();
  await page.getByRole("dialog").getByRole("button", { name, exact: true }).click();
}

test.describe("Organization switcher", () => {
  test("goes on in the other organization as a new document at the start page", async ({
    page,
    context,
  }) => {
    const api = await serve(context, ["Norte", "Sur"]);
    await openBanks(page, "Norte");
    await page.evaluate(() => Object.assign(globalThis, { left: "behind" }));

    const release = api.holdSwitches();
    await choose(page, "Sur");
    const dialog = page.getByRole("dialog");
    await expect(dialog.getByRole("status")).toHaveText("Opening Sur…");
    await page.keyboard.press("Escape");
    await expect(dialog).toBeVisible();
    release();

    await expect(page).toHaveURL(/\/backoffice$/);
    await expect(page.getByTestId(TOPBAR)).toContainText("Sur");
    expect(await page.evaluate(() => "left" in globalThis)).toBe(false);
    await page.goto(BANKS);
    await expect(bankOf(page, "Sur")).toBeVisible();
    await expect(page.getByText("Banco de Norte")).toHaveCount(0);
  });

  test("is done with the keyboard alone, and closing it returns the focus", async ({
    page,
    context,
  }) => {
    await serve(context, ["Norte", "Sur"]);
    await openBanks(page, "Norte");

    await page.getByTestId(TOPBAR).focus();
    await page.keyboard.press("Enter");
    await expect(page.getByRole("button", { name: "Sur", exact: true })).toBeFocused();
    await page.keyboard.press("Escape");
    await expect(page.getByTestId(TOPBAR)).toBeFocused();

    await page.keyboard.press("Enter");
    await expect(page.getByRole("button", { name: "Sur", exact: true })).toBeFocused();
    await page.keyboard.press("Enter");
    await expect(page.getByTestId(TOPBAR)).toContainText("Sur");
  });

  test("stays, says so and takes the focus there when the network is down", async ({
    page,
    context,
  }) => {
    const api = await serve(context, ["Norte", "Sur"]);
    await openBanks(page, "Norte");
    api.failure = "offline";

    await choose(page, "Sur");

    await expect(page.getByTestId("organization-switch__error")).toBeFocused();
    await expect(page.getByRole("dialog")).toHaveCount(0);
    await expect(page).toHaveURL(/\/backoffice\/banks$/);
    await expect(bankOf(page, "Norte")).toBeVisible();
  });

  test("takes an organization that is gone off the list", async ({ page, context }) => {
    const api = await serve(context, ["Norte", "Sur", "Este"]);
    await openBanks(page, "Norte");
    api.failure = "gone";

    await choose(page, "Sur");

    await expect(page.getByTestId("organization-switch__error")).toBeVisible();
    await page.getByTestId(TOPBAR).click();
    await expect(page.getByRole("dialog").getByRole("listitem")).toHaveCount(2);
    await expect(page.getByRole("button", { name: "Sur", exact: true })).toHaveCount(0);
  });

  test("follows the server when the switch happened and its answer was lost", async ({
    page,
    context,
  }) => {
    const api = await serve(context, ["Norte", "Sur"]);
    await openBanks(page, "Norte");
    api.failure = "lost-answer";

    await choose(page, "Sur");

    await expect(page.getByTestId(TOPBAR)).toContainText("Sur");
    await expect(bankOf(page, "Sur")).toBeVisible();
  });

  test("covers the page that was left until the new one loads", async ({ page, context }) => {
    await serve(context, ["Norte", "Sur"]);
    await openBanks(page, "Norte");
    // An empty answer leaves the browser where it was, as a sandboxed frame or a dropped navigation does.
    let answersNothing = true;
    await context.route(
      (url) => url.pathname === "/backoffice",
      (route) =>
        answersNothing && route.request().isNavigationRequest()
          ? route.fulfill({ status: 204 })
          : route.fallback(),
    );

    await choose(page, "Sur");

    const load = page.getByTestId("organization-switch__load");
    await expect(load).toBeFocused({ timeout: 20_000 });
    await page.keyboard.press("Escape");
    await expect(load).toBeVisible();
    answersNothing = false;
    await load.click();
    await expect(page.getByTestId(TOPBAR)).toContainText("Sur");
  });

  test("sends somebody whose session ended to sign in", async ({ page, context }) => {
    const api = await serve(context, ["Norte", "Sur"]);
    await openBanks(page, "Norte");
    api.failure = "signed-out";

    await choose(page, "Sur");

    await expect(page).toHaveURL(/\/login\?next=/);
  });

  test("asks before it discards a form somebody typed into", async ({ page, context }) => {
    const api = await serve(context, ["Norte", "Sur"]);
    await page.goto(`${BANKS}/new`);
    const name = page.getByRole("textbox").first();
    await name.fill("Banco sin guardar");

    await choose(page, "Sur");
    await expect(page.getByTestId("organization-switch__stay")).toBeFocused();
    await page.keyboard.press("Enter");
    await expect(page.getByRole("dialog")).toHaveCount(0);
    await expect(name).toHaveValue("Banco sin guardar");
    expect(api.switches).toBe(0);

    await choose(page, "Sur");
    await page.getByTestId("organization-switch__discard").click();
    await expect(page.getByTestId(TOPBAR)).toContainText("Sur");
  });

  for (const width of [320, 390, 768]) {
    test(`fits ${width}px with names of any length, and shows them whole in the list`, async ({
      page,
      context,
    }) => {
      await page.setViewportSize({ width, height: 780 });
      await serve(context, [LONG, `${LONG} 2`]);
      await page.goto(BANKS);
      const control = page
        .getByTestId(/^organization-control__(topbar|header-mobile)$/)
        .filter({ visible: true });
      await expect(control).toHaveCount(1);
      await expectNoSidewaysScroll(page);

      await control.click();
      const other = page.getByRole("dialog").getByRole("button", { name: `${LONG} 2` });
      await expect(other).toBeVisible();
      expect(await other.evaluate((node) => node.scrollWidth - node.clientWidth)).toBe(0);
      await expect(page.getByRole("dialog")).toBeInViewport({ ratio: 1 });
    });
  }

  test("finds one of fifty", async ({ page, context }) => {
    await serve(context, [
      "Norte",
      ...Array.from({ length: 48 }, (_, n) => `Delegación ${n + 1}`),
      "Pavimentos Ártabros",
    ]);
    await openBanks(page, "Norte");
    await page.getByTestId(TOPBAR).click();
    await expect(page.getByRole("dialog")).toBeInViewport({ ratio: 1 });
    await expect(page.getByTestId("organization-list__filter")).toBeFocused();

    await page.keyboard.type("artabros");
    await expect(page.getByRole("dialog").getByRole("status")).toHaveText("1 organization found.");
    await page.keyboard.press("Tab");
    await page.keyboard.press("Enter");
    await expect(page.getByTestId(TOPBAR)).toContainText("Pavimentos Ártabros");
  });
});

test.describe("The other tabs", () => {
  test("follow without a click", async ({ page, context }) => {
    await serve(context, ["Norte", "Sur"]);
    const other = await context.newPage();
    await openBanks(page, "Norte");
    await openBanks(other, "Norte");

    await choose(page, "Sur");

    await expect(bankOf(other, "Sur")).toBeVisible();
    await expect(other.getByTestId(TOPBAR)).toContainText("Sur");
    await expect(other.getByText("Banco de Norte")).toHaveCount(0);
  });

  test("keep what was not saved in sight, and say why it can no longer be", async ({
    page,
    context,
  }) => {
    await serve(context, ["Norte", "Sur"]);
    const other = await context.newPage();
    await other.goto(`${BANKS}/new`);
    const name = other.getByRole("textbox").first();
    await name.fill("Banco sin guardar");
    await openBanks(page, "Norte");

    await choose(page, "Sur");

    await expect(other.getByTestId("moved-session-notice")).toBeVisible();
    await expect(name).toHaveValue("Banco sin guardar");
    await other.getByTestId("moved-session-notice__reload").click();
    await expect(other.getByTestId(TOPBAR)).toContainText("Sur");
  });

  test("end in the same organization when two of them switch at once", async ({
    page,
    context,
  }) => {
    const api = await serve(context, ["Norte", "Sur", "Este"]);
    const other = await context.newPage();
    await openBanks(page, "Norte");
    await openBanks(other, "Norte");
    const release = api.holdSwitches();
    await choose(page, "Sur");
    await choose(other, "Este");
    await expect.poll(() => api.switches).toBe(2);
    release();

    for (const tab of [page, other]) {
      await expect.poll(() => tab.getByTestId(TOPBAR).textContent()).toContain(api.activeName);
      // A tab that heard of the switch may still be loading by itself, which aborts a navigation of ours.
      await expect(async () => {
        await tab.goto(BANKS);
        await expect(bankOf(tab, api.activeName)).toBeVisible({ timeout: 3_000 });
      }).toPass();
    }
    expect(["Sur", "Este"]).toContain(api.activeName);
  });
});

test.describe("A choice that is owed", () => {
  test("is asked before anything of an organization is requested, and keeps the page wanted", async ({
    page,
    context,
  }) => {
    const asked: string[] = [];
    page.on("request", (request) => {
      const { pathname } = new URL(request.url());
      if (pathname.startsWith("/api/v1/")) asked.push(pathname);
    });
    await serve(context, ["Norte", "Sur"], { owesChoice: true });

    await page.goto(`${BANKS}?after=0190`);

    await expect(page).toHaveURL(/\/choose-organization\?next=%2Fbackoffice%2Fbanks$/);
    await expect(page).toHaveTitle(/Choose organization/);
    await expect(page.getByRole("heading", { level: 1 })).toBeFocused();
    expect(asked).toContain("/api/v1/me");
    expect(asked.filter((path) => path.startsWith("/api/v1/backoffice/"))).toEqual([]);

    await page.getByRole("button", { name: "Sur", exact: true }).click();
    await expect(page).toHaveURL(/\/backoffice\/banks$/);
    await expect(bankOf(page, "Sur")).toBeVisible();
  });

  test("keeps a failure inside the card, on any screen", async ({ page, context }) => {
    const api = await serve(context, ["Norte", "Sur"], { owesChoice: true });
    await page.goto("/backoffice");
    api.failure = "offline";

    await page.getByRole("button", { name: "Sur", exact: true }).click();

    const error = page.getByTestId("choose-organization__error");
    await expect(error).toBeFocused();
    expect(await error.evaluate((node) => node.scrollWidth - node.clientWidth)).toBe(0);
    await expect(error).toBeInViewport({ ratio: 1 });
  });

  test("is settled by the organization the session is already in", async ({ page, context }) => {
    await serve(context, ["Norte", "Sur"], { owesChoice: true });
    await page.goto("/backoffice");

    await page.getByRole("button", { name: "Norte", exact: true }).click();

    await expect(page).toHaveURL(/\/backoffice$/);
    await expect(page.getByTestId(TOPBAR)).toContainText("Norte");
  });

  test("holds nobody whose session has nothing to choose", async ({ page, context }) => {
    await serve(context, ["Norte"], { owesChoice: true });

    await page.goto("/choose-organization");

    await expect(page).toHaveURL(/\/backoffice$/);
    await expect(page.getByTestId(TOPBAR)).toContainText("Norte");
    await expect(page.getByRole("button", { name: /Switch organization/ })).toHaveCount(0);
  });
});
