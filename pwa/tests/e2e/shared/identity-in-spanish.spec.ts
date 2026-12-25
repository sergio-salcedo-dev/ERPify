import { expect, test as anonymous, type Locator, type Page } from "@playwright/test";
import { VIEWPORT_MOBILE } from "../constants";
import { test } from "../fixtures/authenticatedTest";
import { withPreferencesOfItsOwn } from "../fixtures/preferences";

const VIEWPORT_TABLET = { width: 768, height: 1024 };
const VIEWPORT_NARROW = { width: 320, height: 700 };

// No hyphen: a browser wraps at one, and the address has to be unbreakable.
const LONG_EMAIL = "mariadelcarmenfernandezmontenegro@construcciones.test";
const MEMBER_ID = "0190a000-0000-7000-8000-000000000004";
const MEMBER = {
  id: MEMBER_ID,
  email: LONG_EMAIL,
  status: "ACTIVE",
  roles: ["VIEWER"],
  createdAt: "2026-01-04T10:00:00Z",
  updatedAt: "2026-01-04T10:00:00Z",
  hasAvatar: false,
  secondFactorEnabled: true,
  secondFactorLocked: false,
};

/** The widest an entry gets: a long unnamed token, an actor with an id, and an erased resource. */
function auditEntry(position: number, patch: Record<string, unknown>) {
  return {
    id: `0190b000-0000-7000-8000-00000000000${position}`,
    occurredOn: `2026-12-20T10:0${position}:00Z`,
    level: "security",
    actorType: "user",
    actorId: MEMBER_ID,
    correlationId: "0190c000-0000-7000-8000-000000000001",
    resourceType: "OrganizationMembership",
    resourceId: MEMBER_ID,
    actorErased: false,
    resourceErased: false,
    ...patch,
  };
}

const AUDIT_ENTRIES = [
  auditEntry(1, { action: "SECOND_FACTOR_LOCK_ADMINISTRATORS_ALERTED" }),
  auditEntry(2, { action: "ROUTE_BACKOFFICE_BANK_ACCOUNT_EVIDENCE_SEARCH", level: "activity" }),
  auditEntry(3, { action: "GDPR_SUBJECT_ERASED", actorErased: true, resourceErased: true }),
];

function pageOf(data: readonly unknown[]) {
  return {
    data,
    pagination: {
      hasNext: false,
      hasPrev: false,
      count: data.length,
      links: { next: null, prev: null },
    },
  };
}

const SPANISH = { name: "erpify-locale", value: "es" };

/**
 * The page answers in Spanish, and nothing in its content still declares itself English: that declaration is
 * what a surface carries for as long as its copy is English.
 */
async function expectSpanishPage(page: Page, heading: string, loaded: Locator): Promise<void> {
  await expect(page.locator("html")).toHaveAttribute("lang", "es");
  await expect(page.getByRole("heading", { level: 1 })).toHaveText(heading);
  // A count of zero is also what a skeleton answers, so the content comes first.
  await expect(loaded).toBeVisible();
  await expect(page.locator('main [lang="en"]')).toHaveCount(0);
}

async function expectNoSidewaysScroll(page: Page): Promise<void> {
  const overflow = await page.evaluate(
    () => document.documentElement.scrollWidth - document.documentElement.clientWidth,
  );
  expect(overflow).toBeLessThanOrEqual(0);
}

/** Every element of `box` ends within its right edge: a scrollable box never grows, so its own size says nothing. */
async function expectContentInside(box: Locator): Promise<void> {
  await expect(box).toBeVisible();
  const past = await box.evaluate((element) => {
    const { right } = element.getBoundingClientRect();
    return [...element.querySelectorAll("*")]
      .filter((child) => child.getBoundingClientRect().right > right + 1)
      .map((child) => child.outerHTML.slice(0, 120));
  });
  expect(past).toEqual([]);
}

/** The first match on screen: a list holds its narrow and wide layouts at once and hides one. */
function shown(matches: Locator): Locator {
  return matches.filter({ visible: true }).first();
}

anonymous.describe("Credential screens in Spanish", () => {
  anonymous.use({ storageState: { cookies: [], origins: [] } });

  anonymous.beforeEach(async ({ context, baseURL }) => {
    await context.addCookies([{ ...SPANISH, url: baseURL }]);
  });

  anonymous("sign-in names both ways back in, and each leads there", async ({ page }) => {
    await page.goto("/login");
    await page.getByRole("link", { name: "¿Has olvidado tu contraseña?" }).click();
    await expect(page).toHaveURL(/\/forgot-password$/);
    await expectSpanishPage(page, "Restablece tu contraseña", page.getByRole("textbox"));

    await page.goto("/login");
    await page.getByRole("link", { name: "Usar un secreto de recuperación" }).click();
    await expect(page).toHaveURL(/\/recovery$/);
    await expectSpanishPage(
      page,
      "Usa tu secreto de recuperación",
      page.getByTestId("recovery-redeem-form__secret"),
    );
  });

  anonymous("a dead reset link offers a new one", async ({ page }) => {
    await page.goto("/reset-password");
    const newLink = page.getByRole("link", { name: /^Solicitar un enlace nuevo/ });
    await expect(newLink).toBeVisible();
    await expect(page.locator('main [lang="en"]')).toHaveCount(0);
    await newLink.click();
    await expect(page).toHaveURL(/\/forgot-password$/);
  });
});

test.describe("Identity and audit pages in Spanish", () => {
  test.beforeEach(async ({ context, baseURL }) => {
    await withPreferencesOfItsOwn(context);
    await context.addCookies([{ ...SPANISH, url: baseURL }]);
  });

  for (const { path, heading, loaded } of [
    {
      path: "/backoffice/users",
      heading: "Usuarios",
      loaded: (page: Page) => page.locator("main").getByText(/@/),
    },
    {
      path: "/backoffice/users/invite",
      heading: "Invitar a un usuario",
      loaded: (page: Page) => page.getByTestId("invite-user-form"),
    },
    {
      path: "/backoffice/profile",
      heading: "Mi perfil",
      loaded: (page: Page) => page.getByTestId("recovery-secret__state"),
    },
  ]) {
    test(`${path} speaks Spanish and fits a phone and a tablet`, async ({ page }) => {
      await page.setViewportSize(VIEWPORT_MOBILE);
      await page.goto(path);
      await expectSpanishPage(page, heading, shown(loaded(page)));
      await expectNoSidewaysScroll(page);
      await page.setViewportSize(VIEWPORT_TABLET);
      await expect(shown(loaded(page))).toBeVisible();
      await expectNoSidewaysScroll(page);
    });
  }

  for (const act of [
    {
      name: "the erasure",
      open: "Suprimir (RGPD) a este usuario",
      confirm: "Continuar con la supresión",
    },
    { name: "the second factor's reset", open: "Restablecer segundo factor", confirm: null },
  ]) {
    test(`${act.name} of a long address keeps its dialog inside a phone`, async ({ page }) => {
      await page.route(`**/api/v1/backoffice/users/${MEMBER_ID}`, (route) =>
        route.fulfill({ json: { data: MEMBER } }),
      );
      await page.setViewportSize(VIEWPORT_NARROW);
      await page.goto(`/backoffice/users/${MEMBER_ID}`);
      await page.getByRole("button", { name: act.open }).click();
      await expectContentInside(page.getByRole("dialog"));

      if (act.confirm === null) return;
      await page.getByRole("dialog").getByRole("textbox").fill(LONG_EMAIL);
      await page.getByRole("button", { name: act.confirm }).click();
      await expect(page.getByRole("dialog", { name: "Confirma con tu contraseña" })).toBeVisible();
      await expectContentInside(page.getByRole("dialog", { name: "Confirma con tu contraseña" }));
    });
  }

  // An action the catalogue does not name is spelled out from its token and declares itself English, so the
  // rows of a shared stack may hold some; the page around them may not.
  test("the audit trail speaks Spanish around its records", async ({ page }) => {
    await page.setViewportSize(VIEWPORT_MOBILE);
    await page.goto("/backoffice/audit");
    await expect(page.getByRole("heading", { level: 1 })).toHaveText("Auditoría");
    await expect(page.locator("tbody tr[data-level]").first()).toBeVisible();
    await expect(page.locator('main [lang="en"]:not(tbody *)')).toHaveCount(0);
    await expect(page.getByRole("columnheader", { name: "Recurso" })).toBeVisible();
    await expectNoSidewaysScroll(page);
  });
  test("no audit cell runs into the next one", async ({ page }) => {
    await page.route("**/api/v1/backoffice/audit/timeline**", (route) =>
      route.fulfill({ json: pageOf(AUDIT_ENTRIES) }),
    );
    await page.goto("/backoffice/audit");
    const cells = page.locator("tbody tr[data-level] td");
    await expect(cells).toHaveCount(AUDIT_ENTRIES.length * 7);
    for (const width of [390, 768, 1280, 1440]) {
      await page.setViewportSize({ width, height: 900 });
      for (const cell of await cells.all()) await expectContentInside(cell);
      await expectNoSidewaysScroll(page);
    }
  });
});
