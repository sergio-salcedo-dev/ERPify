import { test, expect, type APIRequestContext } from "@playwright/test";

import { E2E_USER_EMAIL, E2E_USER_PASSWORD } from "../constants";

const LOCALE_COOKIE = "erpify-locale";
const LOGIN = "/login";

// A fresh, unauthenticated context: the sign-in form is what is under test.
test.use({ storageState: { cookies: [], origins: [] } });

/**
 * The sign-in document as the server sent it, for a request carrying exactly these headers.
 *
 * `Accept: text/html` is what makes this a page request at all: the edge hands a path to the PWA only when
 * the client asks for an HTML document, and anything else to the API, which answers its own 404 page —
 * a document that also declares `lang="en"`. So the status and the form's own test id are asserted before
 * any language claim: a reply from the wrong server must fail here, not pass as "English".
 */
async function signInDocument(
  request: APIRequestContext,
  headers: Record<string, string>,
): Promise<string> {
  const response = await request.get(LOGIN, { headers: { Accept: "text/html", ...headers } });
  const body = await response.text();

  expect(response.status()).toBe(200);
  expect(body).toContain('data-testid="login-form"');
  return body;
}

/** The `lang` of the document's root element, or `null` when it declares none. */
function declaredLanguage(body: string): string | null {
  return /<html\b[^>]*\slang="([^"]*)"/.exec(body)?.[1] ?? null;
}

/** The text of the document's top heading, tags inside it dropped. */
function headingOf(body: string): string | null {
  const heading = /<h1\b[^>]*>([\s\S]*?)<\/h1>/.exec(body)?.[1];
  return heading === undefined ? null : heading.replace(/<[^>]*>/g, "").trim();
}

/**
 * The language of the server-rendered response, read from the raw body rather than the hydrated DOM: a
 * document that declared one language on the wire and another after hydration would pass a DOM assertion.
 */
test.describe("Sign-in page language (raw response)", () => {
  test("declares and speaks Spanish when the cookie asks for it", async ({ request }) => {
    const body = await signInDocument(request, {
      Cookie: `${LOCALE_COOKIE}=es`,
      "Accept-Language": "en",
    });

    expect(declaredLanguage(body)).toBe("es");
    expect(headingOf(body)).toBe("Iniciar sesión");
  });

  test("declares and speaks English when the browser asks for it", async ({ request }) => {
    const body = await signInDocument(request, { "Accept-Language": "en-US,en;q=0.9" });

    expect(declaredLanguage(body)).toBe("en");
    expect(headingOf(body)).toBe("Sign in");
  });

  test("declares and speaks Spanish when the browser asks for it and no cookie is set", async ({
    request,
  }) => {
    const body = await signInDocument(request, { "Accept-Language": "es-ES,es;q=0.9,en;q=0.8" });

    expect(declaredLanguage(body)).toBe("es");
    expect(headingOf(body)).toBe("Iniciar sesión");
  });

  test("passes over a cookie that names no supported language", async ({ request }) => {
    const body = await signInDocument(request, {
      Cookie: `${LOCALE_COOKIE}=../../es`,
      "Accept-Language": "en",
    });

    expect(declaredLanguage(body)).toBe("en");
    expect(headingOf(body)).toBe("Sign in");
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
