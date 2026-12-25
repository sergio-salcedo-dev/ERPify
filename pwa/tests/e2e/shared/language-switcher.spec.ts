import { expect, test as anonymous, type Page } from "@playwright/test";
import { VIEWPORT_DESKTOP, VIEWPORT_MOBILE } from "../constants";
import { test } from "../fixtures/authenticatedTest";
import { withPreferencesOfItsOwn } from "../fixtures/preferences";

const LOCALE_COOKIE = "erpify-locale";

// The browser of this suite asks for English, so every page starts in it and only the choice made here
// can turn one Spanish. The choice lives in the cookie of each test's own context. Signed in it is also
// stored on the account, which every worker shares, so there it goes to an account of the test's own.

async function expectLanguage(page: Page, language: "en" | "es"): Promise<void> {
  await expect(page.locator("html")).toHaveAttribute("lang", language);
}

/**
 * Collects what a screen reader is told, from both places a page speaks: the shared polite region and the
 * route announcer of the framework, which lives in a shadow root.
 */
async function recordAnnouncements(page: Page): Promise<() => Promise<string[]>> {
  await page.evaluate(() => {
    const spoken: string[] = [];
    Object.assign(globalThis, { __spoken: spoken });
    const listen = (region: Element | null | undefined): void => {
      if (!region) return;
      new MutationObserver(() => {
        const text = region.textContent?.trim();
        if (text) spoken.push(text);
      }).observe(region, { childList: true, characterData: true, subtree: true });
    };
    listen(document.querySelector("[data-live-announcer]"));
    listen(
      document
        .querySelector("next-route-announcer")
        ?.shadowRoot?.querySelector("#__next-route-announcer__"),
    );
  });
  return () => page.evaluate(() => (globalThis as unknown as { __spoken: string[] }).__spoken);
}

anonymous.describe("Language switcher on the sign-in page", () => {
  anonymous.use({ storageState: { cookies: [], origins: [] } });

  anonymous("the choice survives a reload and reaches a new tab", async ({ page, context }) => {
    await page.goto("/login");
    await expectLanguage(page, "en");

    await page.getByTestId("auth-layout__language--es").click();
    await expectLanguage(page, "es");
    await expect(page.getByRole("heading", { level: 1 })).toHaveText("Iniciar sesión");
    await expect(page).toHaveTitle("Iniciar sesión");

    await page.reload();
    await expectLanguage(page, "es");
    await expect(page.getByTestId("auth-layout__language--es")).toHaveAttribute(
      "aria-pressed",
      "true",
    );

    const tab = await context.newPage();
    await tab.goto("/login");
    await expectLanguage(tab, "es");
    await expect(tab.getByRole("heading", { level: 1 })).toHaveText("Iniciar sesión");

    const cookie = (await context.cookies()).find(({ name }) => name === LOCALE_COOKIE);
    expect(cookie).toMatchObject({ value: "es", path: "/", sameSite: "Lax", secure: true });
    expect(cookie?.httpOnly).toBe(false);
  });

  anonymous(
    "a switch from the keyboard keeps the page, the form and the focus, and is announced once",
    async ({ page }) => {
      await page.goto("/login?next=%2Fbackoffice%2Fbanks");
      await page.getByTestId("login-form__email").fill("ada@erpify.test");
      const announcements = await recordAnnouncements(page);

      const spanish = page.getByTestId("auth-layout__language--es");
      await spanish.focus();
      await page.keyboard.press("Enter");
      await expectLanguage(page, "es");

      await expect(page).toHaveURL(/\/login\?next=%2Fbackoffice%2Fbanks$/);
      await expect(page.getByTestId("login-form__email")).toHaveValue("ada@erpify.test");
      await expect(spanish).toBeFocused();
      // The framework may also name the page, since its title changed with the language. That names the
      // page, not the change, so the change itself is what has to be said, and said once.
      await expect.poll(announcements).toContain("Idioma cambiado a español.");
      const others = (await announcements()).filter(
        (said) => said !== "Idioma cambiado a español.",
      );
      expect(await announcements()).toHaveLength(others.length + 1);
      expect(others.every((said) => said === "Iniciar sesión")).toBe(true);
    },
  );

  anonymous(
    "a tab catches up with the language chosen in another one, and the last press wins",
    async ({ page: first, context }) => {
      await first.goto("/login");
      await first.getByTestId("login-form__email").fill("ada@erpify.test");
      const second = await context.newPage();
      await second.goto("/login");
      await second.getByTestId("auth-layout__language--es").click();
      await expectLanguage(second, "es");

      // Headless tabs are all shown and focused at once, so coming back to one is told to it here.
      await first.evaluate(() => globalThis.dispatchEvent(new Event("focus")));
      await expectLanguage(first, "es");
      await expect(first).toHaveTitle("Iniciar sesión");
      await expect(first.getByTestId("login-form__email")).toHaveValue("ada@erpify.test");

      // The second tab still shows Spanish as its own when it is pressed again, after the first left it.
      await first.getByTestId("auth-layout__language--en").click();
      await expectLanguage(first, "en");
      await second.getByTestId("auth-layout__language--es").click();
      await expect
        .poll(
          async () => (await context.cookies()).find(({ name }) => name === LOCALE_COOKIE)?.value,
        )
        .toBe("es");
      await second.reload();
      await expectLanguage(second, "es");
    },
  );

  anonymous(
    "offline, a switch is refused and says so, and the form stays",
    async ({ page, context }) => {
      await page.goto("/login");
      await expect(page.getByRole("group", { name: "Language" })).toBeVisible();
      await page.getByTestId("login-form__email").fill("ada@erpify.test");

      await context.setOffline(true);
      await page.getByTestId("auth-layout__language--es").click();

      await expect(
        page.getByText(/You are offline, so the language was not changed/),
      ).toBeVisible();
      await expectLanguage(page, "en");
      await expect(page.getByTestId("login-form__email")).toHaveValue("ada@erpify.test");
    },
  );
});

test.describe("Language switcher in the back office", () => {
  test.use({ viewport: VIEWPORT_DESKTOP });
  test.beforeEach(({ context }) => withPreferencesOfItsOwn(context));

  test("the shell follows the choice across a reload", async ({ page }) => {
    await page.goto("/backoffice/clients");
    await page.getByTestId("bo-layout__topbar-language--es").click();

    await expectLanguage(page, "es");
    await expect(page.getByRole("heading", { level: 1 })).toHaveText("Clientes");
    await expect(page).toHaveTitle("Clientes");
    await expect(page.getByTestId("planned-module__status")).toHaveText("Aún no disponible");

    await page.reload();
    await expectLanguage(page, "es");
    await expect(page.getByRole("button", { name: "Ir a una página" })).toBeVisible();
  });

  test("a page whose words only the server holds changes language where it is", async ({
    page,
  }) => {
    await page.goto("/backoffice/roadmap");
    await page.getByTestId("bo-layout__topbar-language--es").click();
    await expectLanguage(page, "es");
    await expect(page).toHaveTitle("Hoja de ruta del producto");

    const heading = page.getByRole("heading", { level: 1 });
    await expect(heading).toHaveText("Hoja de ruta del producto");
    expect(await heading.evaluate((node) => node.closest("[lang]")?.getAttribute("lang"))).toBe(
      "es",
    );
  });

  test("a page reached after another tab switched brings the shell with it", async ({
    page,
    context,
  }) => {
    await page.goto("/backoffice");
    const other = await context.newPage();
    await other.goto("/backoffice");
    await other.getByTestId("bo-layout__topbar-language--es").click();
    await expectLanguage(other, "es");

    // Reached without a page load, so the shell on screen is the one that was already in English.
    await page.getByTestId("bo-layout__topbar-notifications").click();
    await expect(page.getByRole("heading", { level: 1 })).toHaveText("Notificaciones");
    await expectLanguage(page, "es");
    await page.getByTestId("bo-layout__topbar-language--en").click();
    await expect(page.getByRole("heading", { level: 1 })).toHaveText("Notifications");
    await expect(page).toHaveTitle("Notifications");
    await expectLanguage(page, "en");
  });

  test("the profile settings offer it too", async ({ page }) => {
    await page.goto("/backoffice/profile/settings");
    await page.getByTestId("profile-settings__language-switcher--es").click();

    await expectLanguage(page, "es");
    await expect(page.getByRole("heading", { level: 1 })).toHaveText("Ajustes del perfil");
  });
});

test.describe("Language switcher in the mobile drawer", () => {
  test.use({ viewport: VIEWPORT_MOBILE });
  test.beforeEach(({ context }) => withPreferencesOfItsOwn(context));

  test("switches without closing the drawer", async ({ page }) => {
    await page.goto("/backoffice");
    await page.getByRole("button", { name: "Open navigation menu" }).click();
    await page.getByTestId("bo-layout__sidebar-mobile-language--es").click();

    await expectLanguage(page, "es");
    await expect(page.getByRole("dialog", { name: "Menú de navegación" })).toBeVisible();
  });
});
