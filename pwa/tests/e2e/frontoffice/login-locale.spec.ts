import { test, expect } from "@playwright/test";

import { E2E_USER_EMAIL, E2E_USER_PASSWORD } from "../constants";

const LOCALE_COOKIE = "erpify-locale";
const LOGIN = "/login";

// A fresh, unauthenticated context: the sign-in form is what is under test.
test.use({ storageState: { cookies: [], origins: [] } });

/**
 * The language of the server-rendered response, read from the raw body rather than the hydrated DOM: a
 * document that declared one language on the wire and another after hydration would pass a DOM assertion.
 */
test.describe("Sign-in page language (raw response)", () => {
  test("declares and speaks Spanish when the cookie asks for it", async ({ request }) => {
    const response = await request.get(LOGIN, {
      headers: { Cookie: `${LOCALE_COOKIE}=es`, "Accept-Language": "en" },
    });
    const body = await response.text();

    expect(body).toMatch(/<html[^>]*\slang="es"/);
    expect(body).toContain("Iniciar sesión");
    expect(body).not.toContain(">Sign in<");
  });

  test("declares and speaks English when the browser asks for it", async ({ request }) => {
    const response = await request.get(LOGIN, { headers: { "Accept-Language": "en-US,en;q=0.9" } });
    const body = await response.text();

    expect(body).toMatch(/<html[^>]*\slang="en"/);
    expect(body).toContain(">Sign in<");
  });

  test("passes over a cookie that names no supported language", async ({ request }) => {
    const response = await request.get(LOGIN, {
      headers: { Cookie: `${LOCALE_COOKIE}=../../es`, "Accept-Language": "en" },
    });
    const body = await response.text();

    expect(body).toMatch(/<html[^>]*\slang="en"/);
    expect(body).not.toContain("../../es");
  });
});

test.describe("Sign-in in Spanish (real API)", () => {
  test("renders the form in Spanish and signs in", async ({ page, context, baseURL }) => {
    await context.addCookies([{ name: LOCALE_COOKIE, value: "es", url: baseURL }]);
    await page.goto(LOGIN);

    await expect(page.locator("html")).toHaveAttribute("lang", "es");
    await expect(page.getByRole("heading", { level: 1 })).toHaveText("Iniciar sesión");
    await expect(page.getByTestId("login-form__submit")).toHaveText("Iniciar sesión");
    await expect(page.getByTestId("login-form__recovery-link")).toHaveText(
      "Usar un secreto de recuperación",
    );

    await page.getByTestId("login-form__email").fill(E2E_USER_EMAIL);
    await page.getByTestId("login-form__password").fill(E2E_USER_PASSWORD);
    await page.getByTestId("login-form__submit").click();

    await expect(page).toHaveURL(/\/backoffice/);
  });
});
