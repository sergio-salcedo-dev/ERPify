import auditEn from "../../../../../messages/en/audit.json";
import authEn from "../../../../../messages/en/auth.json";
import bankAccountsEn from "../../../../../messages/en/bankAccounts.json";
import banksEn from "../../../../../messages/en/banks.json";
import componentsEn from "../../../../../messages/en/components.json";
import errorsEn from "../../../../../messages/en/errors.json";
import historyEn from "../../../../../messages/en/history.json";
import preferencesEn from "../../../../../messages/en/preferences.json";
import profileEn from "../../../../../messages/en/profile.json";
import routesEn from "../../../../../messages/en/routes.json";
import shellEn from "../../../../../messages/en/shell.json";
import usersEn from "../../../../../messages/en/users.json";
import validationEn from "../../../../../messages/en/validation.json";
import auditEs from "../../../../../messages/es/audit.json";
import authEs from "../../../../../messages/es/auth.json";
import bankAccountsEs from "../../../../../messages/es/bankAccounts.json";
import banksEs from "../../../../../messages/es/banks.json";
import componentsEs from "../../../../../messages/es/components.json";
import errorsEs from "../../../../../messages/es/errors.json";
import historyEs from "../../../../../messages/es/history.json";
import preferencesEs from "../../../../../messages/es/preferences.json";
import profileEs from "../../../../../messages/es/profile.json";
import routesEs from "../../../../../messages/es/routes.json";
import shellEs from "../../../../../messages/es/shell.json";
import usersEs from "../../../../../messages/es/users.json";
import validationEs from "../../../../../messages/es/validation.json";
import { Locale } from "../domain/Locale";

/** The key set every locale answers to. English is its source; the other locales mirror it exactly. */
export interface Messages {
  /** The audit investigation screen. */
  audit: typeof auditEn;
  auth: typeof authEn;
  bankAccounts: typeof bankAccountsEn;
  banks: typeof banksEn;
  /** Copy the shared `components/erpify` pieces own, whatever surface mounts them. */
  components: typeof componentsEn;
  errors: typeof errorsEn;
  /** What names an audit entry and its diff, on the audit screen and in the history of any record. */
  history: typeof historyEn;
  preferences: typeof preferencesEn;
  /** A person's own account: password, second step, recovery secret, sessions. */
  profile: typeof profileEn;
  /** What each route is called: its document title, and the menu entry and heading that repeat it. */
  routes: typeof routesEn;
  /** The back-office chrome, its dashboard and the page a planned module renders. */
  shell: typeof shellEn;
  /** The user register, the invitation and what an administrator does to an account. */
  users: typeof usersEn;
  /** What a form says about a value it refuses before sending it. */
  validation: typeof validationEn;
}

/**
 * Every catalogue the application can render, by locale and namespace. Stated as static imports, so the
 * only thing that selects a catalogue is a {@link Locale} that already passed the allowlist: no request
 * value is ever turned into a path.
 */
export const CATALOGUES: Readonly<Record<Locale, Messages>> = {
  [Locale.EN]: {
    audit: auditEn,
    auth: authEn,
    bankAccounts: bankAccountsEn,
    banks: banksEn,
    components: componentsEn,
    errors: errorsEn,
    history: historyEn,
    preferences: preferencesEn,
    profile: profileEn,
    routes: routesEn,
    shell: shellEn,
    users: usersEn,
    validation: validationEn,
  },
  [Locale.ES]: {
    audit: auditEs,
    auth: authEs,
    bankAccounts: bankAccountsEs,
    banks: banksEs,
    components: componentsEs,
    errors: errorsEs,
    history: historyEs,
    preferences: preferencesEs,
    profile: profileEs,
    routes: routesEs,
    shell: shellEs,
    users: usersEs,
    validation: validationEs,
  },
};
