import { expect, test, type APIRequestContext, type Page } from "../fixtures/authenticatedTest";
import { E2E_USER_EMAIL, E2E_USER_PASSWORD, VIEWPORT_DESKTOP } from "../constants";
import {
  cleanUp,
  closeBankAccount,
  createBankAccount,
  deleteBankAccount,
  type CleanupStep,
} from "../fixtures/bank-accounts-real-api";
import {
  createApiContext,
  deleteBank,
  filterByName,
  uniqueRunPrefix,
} from "../fixtures/banks-real-api";
import { apiBaseURL } from "../fixtures/api";
import { withPreferencesOfItsOwn } from "../fixtures/preferences";
import { rawKeysIn, shownText } from "../helpers/raw-keys";

/**
 * The same walk in each language against the real API: sign in, list banks, be refused by the form and by the
 * API, create a bank, open it and its account, change language on the profile and meet two error pages.
 *
 * What each surface says in detail belongs to its own specs. This one holds the application together: whatever
 * page the walk reaches, the document, its title and its heading speak one language and no key is on screen.
 * The language comes from what the browser asks for, so nothing is chosen until the profile.
 */
const COPY = {
  en: {
    browser: "en-GB",
    signIn: "Sign in",
    dashboard: "Dashboard",
    banks: "Banks",
    newBank: "New bank",
    nameRequired: "The name field is required.",
    nameRefused: "The name must not exceed 255 characters.",
    created: "Bank created",
    bankDetail: "Bank detail",
    bankAccounts: "Bank accounts",
    bankAccountsHeading: "Bank Accounts",
    accountDetail: "Bank account detail",
    accountStatus: "Active",
    profile: "My profile",
    profileSettings: "Profile settings",
    pageNotFound: "Page not found",
    bankNotFound: "Bank not found",
  },
  es: {
    browser: "es-ES",
    signIn: "Iniciar sesión",
    dashboard: "Panel de control",
    banks: "Bancos",
    newBank: "Nuevo banco",
    nameRequired: "El nombre es obligatorio.",
    nameRefused: "El nombre no puede superar los 255 caracteres.",
    created: "Banco creado",
    bankDetail: "Detalle del banco",
    bankAccounts: "Cuentas bancarias",
    bankAccountsHeading: "Cuentas bancarias",
    accountDetail: "Detalle de la cuenta bancaria",
    accountStatus: "Activa",
    profile: "Mi perfil",
    profileSettings: "Ajustes del perfil",
    pageNotFound: "Página no encontrada",
    bankNotFound: "Banco no encontrado",
  },
} as const;

type Language = keyof typeof COPY;

/** 200 characters the form admits and the API refuses: each one is two in the column it folds the name into. */
const NAME_ONLY_THE_API_REFUSES = "Æ".repeat(200);
const NO_SUCH_BANK = "0190ffff-aaaa-7bbb-8ccc-0d1e2f3a4b5c";

/** `named` is what the page shows as the machine writes it, in a form a catalogue key has too. */
async function expectNoRawKey(page: Page, named: readonly string[] = []): Promise<void> {
  expect(rawKeysIn(await page.evaluate(shownText)).filter((key) => !named.includes(key))).toEqual(
    [],
  );
}

async function expectPageIn(
  page: Page,
  language: Language,
  { title, heading = title, named }: { title: string; heading?: string; named?: readonly string[] },
): Promise<void> {
  await expect(page).toHaveTitle(title);
  await expect(page.locator("html")).toHaveAttribute("lang", language);
  await expect(page.getByRole("heading", { level: 1 })).toHaveText(heading);
  await expectNoRawKey(page, named);
}

for (const [language, other] of [
  ["en", "es"],
  ["es", "en"],
] as const) {
  const copy = COPY[language];

  test.describe(`The application in ${language}`, () => {
    test.use({
      viewport: VIEWPORT_DESKTOP,
      locale: copy.browser,
      storageState: { cookies: [], origins: [] },
    });

    const name = uniqueRunPrefix(`Walk-${language}`);
    let api: APIRequestContext;
    let bankId: string | undefined;
    let accountId: string | undefined;

    test.beforeAll(async ({ workerStorageState }) => {
      api = await createApiContext(workerStorageState);
    });

    test.afterAll(async () => {
      const [account, bank] = [accountId, bankId];
      const steps: CleanupStep[] = [];
      if (account !== undefined) {
        steps.push(
          [`close account ${account}`, () => closeBankAccount(api, account)],
          [`delete account ${account}`, () => deleteBankAccount(api, account)],
        );
      }
      if (bank !== undefined) steps.push([`delete bank ${bank}`, () => deleteBank(api, bank)]);
      await cleanUp(`two-languages-real-api ${language}`, api, steps);
    });

    // The walk signs in by itself, so the session it opened is its own to close.
    test.afterEach(async ({ context }) => {
      try {
        await context.request.post(`${apiBaseURL()}/api/v1/sessions/revoke-current`, {
          headers: { Origin: apiBaseURL() },
        });
      } catch (error: unknown) {
        console.warn(`[two-languages-real-api ${language}] session revoke failed:`, error);
      }
    });

    test("speaks one language from the sign-in page to an error page", async ({
      page,
      context,
    }) => {
      test.slow();
      await withPreferencesOfItsOwn(context);

      await test.step("sign in", async () => {
        await page.goto("/login");
        await expectPageIn(page, language, { title: copy.signIn });
        await page.getByTestId("login-form__email").fill(E2E_USER_EMAIL);
        await page.getByTestId("login-form__password").fill(E2E_USER_PASSWORD);
        await page.getByTestId("login-form__submit").click();
        await expect(page).toHaveURL(/\/backoffice$/);
        // The links wait for the session, which the browser asks for after the page is drawn.
        await expect(
          page.getByTestId("dashboard__quick-access-link-/backoffice/banks"),
        ).toBeVisible();
        await expectPageIn(page, language, { title: copy.dashboard });
      });

      await test.step("a bank is refused by the form, then by the API, then created", async () => {
        await page.goto("/backoffice/banks");
        await expect(page.getByTestId("banks-list")).toHaveAttribute(
          "data-state",
          /^(ready|empty)$/,
        );
        await expectPageIn(page, language, { title: copy.banks });

        // An empty list offers the same link a second time.
        await page.getByRole("link", { name: copy.newBank }).first().click();
        await expect(page.getByTestId("bank-form")).toHaveAttribute("data-hydrated", "true");
        await expectPageIn(page, language, { title: copy.newBank });

        const field = page.getByTestId("bank-form__name");
        await page.getByTestId("bank-form__short-name").fill(name);
        await page.getByTestId("bank-form__submit").click();
        await expect(page.getByText(copy.nameRequired)).toBeVisible();
        await expect(field).toHaveAttribute("aria-invalid", "true");

        await field.fill(NAME_ONLY_THE_API_REFUSES);
        const refusal = page.waitForResponse(
          (response) => response.request().method() === "POST" && response.status() === 422,
        );
        await page.getByTestId("bank-form__submit").click();
        expect((await refusal).headers()["content-language"]).toBe(language);
        const refused = page.getByText(copy.nameRefused);
        await expect(refused).toBeVisible();
        expect(await refused.evaluate((node) => node.closest("[lang]")?.getAttribute("lang"))).toBe(
          language,
        );
        await expect(field).toHaveAttribute("aria-invalid", "true");
        await expectNoRawKey(page);

        await field.fill(name);
        const creation = page.waitForResponse(
          (response) => response.request().method() === "POST" && response.status() === 201,
        );
        await page.getByTestId("bank-form__submit").click();
        // Read before any copy is asserted, so a wrong word still leaves a bank the cleanup can find.
        bankId = ((await (await creation).json()) as { data: { id: string } }).data.id;
        await expect(page.getByText(copy.created)).toBeVisible();
        await expect(page).toHaveURL(new RegExp(`/backoffice/banks/${bankId}$`));
        await expectPageIn(page, language, { title: copy.bankDetail, heading: name });
      });

      await test.step("the bank is found in the list and opened", async () => {
        await page.goto("/backoffice/banks");
        await filterByName(page, name);
        await page.getByRole("cell", { name, exact: true }).first().click();
        await expect(page).toHaveURL(new RegExp(`/backoffice/banks/${bankId}$`));
        await expectPageIn(page, language, { title: copy.bankDetail, heading: name });
      });

      await test.step("its account is read", async () => {
        const holder = `${name} Holder`;
        accountId = await createBankAccount(api, bankId ?? "", holder);
        await page.goto("/backoffice/bank-accounts");
        await expect(page.getByTestId("bank-accounts-list")).toHaveAttribute("data-state", "ready");
        await expectPageIn(page, language, {
          title: copy.bankAccounts,
          heading: copy.bankAccountsHeading,
        });

        await page.goto(`/backoffice/bank-accounts/${accountId}`);
        await expect(page.getByTestId("bank-accounts-detail__status")).toHaveText(
          copy.accountStatus,
        );
        await expectPageIn(page, language, { title: copy.accountDetail, heading: holder });
      });

      await test.step("the profile changes the language, and a reload keeps it", async () => {
        await page.goto("/backoffice/profile");
        await expect(page.getByTestId("recovery-secret__state")).toBeVisible();
        const permissions = await page
          .getByTestId("account-profile__field-permissions")
          .getByText(/^\w+\.\w+$/)
          .allInnerTexts();
        await expectPageIn(page, language, { title: copy.profile, named: permissions });

        await page.goto("/backoffice/profile/settings");
        await expectPageIn(page, language, { title: copy.profileSettings });
        for (const chosen of [other, language]) {
          await page.getByTestId(`profile-settings__language-switcher--${chosen}`).click();
          await expectPageIn(page, chosen, { title: COPY[chosen].profileSettings });
          await page.reload();
          await expectPageIn(page, chosen, { title: COPY[chosen].profileSettings });
        }
      });

      await test.step("a page and a bank that do not exist say so", async () => {
        const answer = await page.goto("/backoffice/this-segment-does-not-exist");
        expect(answer?.status()).toBe(404);
        await expect(page.getByTestId("not-found")).toBeVisible();
        await expectPageIn(page, language, {
          title: `${copy.pageNotFound} · Erpify`,
          heading: copy.pageNotFound,
        });

        await page.goto(`/backoffice/banks/${NO_SUCH_BANK}`);
        await expect(page.getByRole("heading", { name: copy.bankNotFound })).toBeVisible();
        await expect(page).toHaveTitle(copy.bankDetail);
        await expect(page.locator("html")).toHaveAttribute("lang", language);
        await expectNoRawKey(page);
      });
    });
  });
}
