import { expect, request, test, type Browser, type Page } from "@playwright/test";
import {
  E2E_LANGUAGE_USER_EMAIL,
  E2E_LANGUAGE_USER_PASSWORD,
  VIEWPORT_DESKTOP,
} from "../constants";
import { apiBaseURL } from "../fixtures/api";
import { ensureLiveRecoverySecret } from "../fixtures/recovery-secret-api";
import { clickUntilVisible } from "../helpers/click-until-visible";

/**
 * Real-API E2E for the stored language: a person chooses one on a browser and finds it on another they never
 * used, in both directions, and a sign-out leaves the browser in it.
 *
 * It signs in as its OWN seeded administrator (`E2E_LANGUAGE_USER_*`): a stored language decides the language of
 * every page an identity opens. No step assumes what an earlier run left stored, since nothing puts it back to
 * "never chosen"; that case belongs to the unit tests.
 */
const PREFERENCES_PATH = "/api/v1/me/preferences";
const LOCALE_COOKIE = "erpify-locale";

/** A browser nobody has used, which asks for English. */
async function newDevice(browser: Browser): Promise<Page> {
  const context = await browser.newContext({
    viewport: VIEWPORT_DESKTOP,
    ignoreHTTPSErrors: true,
    locale: "en-US",
    storageState: { cookies: [], origins: [] },
  });
  return context.newPage();
}

async function signIn(page: Page): Promise<void> {
  await page.goto("/login");
  await expect(page.locator("html")).toHaveAttribute("lang", "en");
  await page.getByTestId("login-form__email").fill(E2E_LANGUAGE_USER_EMAIL);
  await page.getByTestId("login-form__password").fill(E2E_LANGUAGE_USER_PASSWORD);
  await page.getByTestId("login-form__submit").click();
  await expect(page).toHaveURL(/\/backoffice/);
}

async function choose(page: Page, language: "en" | "es"): Promise<void> {
  const stored = page.waitForResponse(
    (response) =>
      response.url().endsWith(PREFERENCES_PATH) &&
      response.request().method() === "PUT" &&
      response.request().postDataJSON()?.language === language,
  );
  await page.getByTestId(`bo-layout__topbar-language--${language}`).click();
  expect((await stored).status()).toBe(200);
  await expect(page.locator("html")).toHaveAttribute("lang", language);
}

test("a language chosen on one device is the one the next device opens in", async ({
  browser,
}, testInfo) => {
  testInfo.skip(
    testInfo.repeatEachIndex > 0,
    "a repetition would run beside the first one and choose languages for the same identity",
  );

  // An administrator with no recovery secret meets the enrolment step instead of the shell.
  const api = await request.newContext({ baseURL: apiBaseURL(), ignoreHTTPSErrors: true });
  const session = await api.post("/api/v1/backoffice/login", {
    data: { email: E2E_LANGUAGE_USER_EMAIL, password: E2E_LANGUAGE_USER_PASSWORD },
    headers: { "Content-Type": "application/json", Origin: apiBaseURL() },
  });
  expect(session.status()).toBe(204);
  await ensureLiveRecoverySecret(api, E2E_LANGUAGE_USER_PASSWORD);
  await api.dispose();

  const laptop = await newDevice(browser);
  await signIn(laptop);
  await choose(laptop, "es");

  const phone = await newDevice(browser);
  await signIn(phone);
  await expect(phone.locator("html")).toHaveAttribute("lang", "es");
  await expect(phone.getByTestId("bo-layout__topbar-language--es")).toHaveAttribute(
    "aria-pressed",
    "true",
  );
  const cookies = await phone.context().cookies();
  expect(cookies.find(({ name }) => name === LOCALE_COOKIE)?.value).toBe("es");

  await choose(phone, "en");
  await laptop.reload();
  await expect(laptop.locator("html")).toHaveAttribute("lang", "en");

  // Left in Spanish, which this browser would not ask for: only the cookie can still say so signed out.
  await choose(laptop, "es");
  await clickUntilVisible(
    laptop.getByRole("button", { name: "Perfil de usuario" }),
    laptop.getByRole("button", { name: "Cerrar sesión" }),
  );
  await laptop.getByRole("button", { name: "Cerrar sesión" }).click();
  await expect(laptop).not.toHaveURL(/\/backoffice/);
  await laptop.goto("/login");
  await expect(laptop.getByTestId("login-form")).toBeVisible();
  await expect(laptop.locator("html")).toHaveAttribute("lang", "es");

  await laptop.context().close();
  await phone.context().close();
});
