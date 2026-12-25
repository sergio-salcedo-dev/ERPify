import type { BrowserContext } from "@playwright/test";

interface StoredPreferences {
  theme: string | null;
  language: string | null;
}

/**
 * Answers the preferences of the signed-in person from this test instead of the account.
 *
 * Every worker signs in as the same seeded user, and a stored language decides the language of every page
 * that user opens. Nothing puts one back to "never chosen" either, so a spec that let a choice through
 * would leave every other one running in it. Storing on a real account is `language-real-api.spec.ts`'s.
 */
export async function withPreferencesOfItsOwn(context: BrowserContext): Promise<void> {
  let stored: StoredPreferences = { theme: null, language: null };
  await context.route("**/api/v1/me/preferences", async (route) => {
    if (route.request().method() === "PUT") {
      stored = { ...stored, ...(route.request().postDataJSON() as Partial<StoredPreferences>) };
    }
    await route.fulfill({ json: { data: stored } });
  });
}
