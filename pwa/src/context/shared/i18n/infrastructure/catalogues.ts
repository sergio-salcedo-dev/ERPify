import authEn from "../../../../../messages/en/auth.json";
import bankAccountsEn from "../../../../../messages/en/bankAccounts.json";
import banksEn from "../../../../../messages/en/banks.json";
import componentsEn from "../../../../../messages/en/components.json";
import errorsEn from "../../../../../messages/en/errors.json";
import preferencesEn from "../../../../../messages/en/preferences.json";
import routesEn from "../../../../../messages/en/routes.json";
import shellEn from "../../../../../messages/en/shell.json";
import authEs from "../../../../../messages/es/auth.json";
import bankAccountsEs from "../../../../../messages/es/bankAccounts.json";
import banksEs from "../../../../../messages/es/banks.json";
import componentsEs from "../../../../../messages/es/components.json";
import errorsEs from "../../../../../messages/es/errors.json";
import preferencesEs from "../../../../../messages/es/preferences.json";
import routesEs from "../../../../../messages/es/routes.json";
import shellEs from "../../../../../messages/es/shell.json";
import { Locale } from "../domain/Locale";

/** The key set every locale answers to. English is its source; the other locales mirror it exactly. */
export interface Messages {
  auth: typeof authEn;
  bankAccounts: typeof bankAccountsEn;
  banks: typeof banksEn;
  /** Copy the shared `components/erpify` pieces own, whatever surface mounts them. */
  components: typeof componentsEn;
  errors: typeof errorsEn;
  preferences: typeof preferencesEn;
  /** What each route is called: its document title, and the menu entry and heading that repeat it. */
  routes: typeof routesEn;
  /** The back-office chrome, its dashboard and the page a planned module renders. */
  shell: typeof shellEn;
}

/**
 * Every catalogue the application can render, by locale and namespace. Stated as static imports, so the
 * only thing that selects a catalogue is a {@link Locale} that already passed the allowlist: no request
 * value is ever turned into a path.
 */
export const CATALOGUES: Readonly<Record<Locale, Messages>> = {
  [Locale.EN]: {
    auth: authEn,
    bankAccounts: bankAccountsEn,
    banks: banksEn,
    components: componentsEn,
    errors: errorsEn,
    preferences: preferencesEn,
    routes: routesEn,
    shell: shellEn,
  },
  [Locale.ES]: {
    auth: authEs,
    bankAccounts: bankAccountsEs,
    banks: banksEs,
    components: componentsEs,
    errors: errorsEs,
    preferences: preferencesEs,
    routes: routesEs,
    shell: shellEs,
  },
};
