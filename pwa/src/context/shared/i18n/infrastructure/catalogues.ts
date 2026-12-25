import aboutEn from "../../../../../messages/en/about.json";
import auditEn from "../../../../../messages/en/audit.json";
import authEn from "../../../../../messages/en/auth.json";
import bankAccountsEn from "../../../../../messages/en/bankAccounts.json";
import banksEn from "../../../../../messages/en/banks.json";
import componentsEn from "../../../../../messages/en/components.json";
import documentsEn from "../../../../../messages/en/documents.json";
import errorsEn from "../../../../../messages/en/errors.json";
import flowEn from "../../../../../messages/en/flow.json";
import historyEn from "../../../../../messages/en/history.json";
import landingEn from "../../../../../messages/en/landing.json";
import organizationEn from "../../../../../messages/en/organization.json";
import preferencesEn from "../../../../../messages/en/preferences.json";
import profileEn from "../../../../../messages/en/profile.json";
import roadmapEn from "../../../../../messages/en/roadmap.json";
import routesEn from "../../../../../messages/en/routes.json";
import shellEn from "../../../../../messages/en/shell.json";
import systemStatusEn from "../../../../../messages/en/systemStatus.json";
import usersEn from "../../../../../messages/en/users.json";
import validationEn from "../../../../../messages/en/validation.json";
import aboutEs from "../../../../../messages/es/about.json";
import auditEs from "../../../../../messages/es/audit.json";
import authEs from "../../../../../messages/es/auth.json";
import bankAccountsEs from "../../../../../messages/es/bankAccounts.json";
import banksEs from "../../../../../messages/es/banks.json";
import componentsEs from "../../../../../messages/es/components.json";
import documentsEs from "../../../../../messages/es/documents.json";
import errorsEs from "../../../../../messages/es/errors.json";
import flowEs from "../../../../../messages/es/flow.json";
import historyEs from "../../../../../messages/es/history.json";
import landingEs from "../../../../../messages/es/landing.json";
import organizationEs from "../../../../../messages/es/organization.json";
import preferencesEs from "../../../../../messages/es/preferences.json";
import profileEs from "../../../../../messages/es/profile.json";
import roadmapEs from "../../../../../messages/es/roadmap.json";
import routesEs from "../../../../../messages/es/routes.json";
import shellEs from "../../../../../messages/es/shell.json";
import systemStatusEs from "../../../../../messages/es/systemStatus.json";
import usersEs from "../../../../../messages/es/users.json";
import validationEs from "../../../../../messages/es/validation.json";
import { Locale } from "../domain/Locale";

/** The key set every locale answers to. English is its source; the other locales mirror it exactly. */
export interface Messages {
  /** The page that says what ERPify is and draws its domain model. */
  about: typeof aboutEn;
  /** The audit investigation screen. */
  audit: typeof auditEn;
  auth: typeof authEn;
  bankAccounts: typeof bankAccountsEn;
  banks: typeof banksEn;
  /** Copy the shared `components/erpify` pieces own, whatever surface mounts them. */
  components: typeof componentsEn;
  /** The pages that show a filed document. */
  documents: typeof documentsEn;
  errors: typeof errorsEn;
  /** The page that explains how ERPify works, step by step. */
  flow: typeof flowEn;
  /** What names an audit entry and its diff, on the audit screen and in the history of any record. */
  history: typeof historyEn;
  /** The public pages' navigation and footer, and the landing page. */
  landing: typeof landingEn;
  organization: typeof organizationEn;
  preferences: typeof preferencesEn;
  /** A person's own account: password, second step, recovery secret, sessions. */
  profile: typeof profileEn;
  /** The roadmap page, and what each module is called and covers, which the planned pages show too. */
  roadmap: typeof roadmapEn;
  /** What each route is called: its document title, and the menu entry and heading that repeat it. */
  routes: typeof routesEn;
  /** The back-office chrome, its dashboard and the page a planned module renders. */
  shell: typeof shellEn;
  /** The public status page and the back-office health page. */
  systemStatus: typeof systemStatusEn;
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
    about: aboutEn,
    audit: auditEn,
    auth: authEn,
    bankAccounts: bankAccountsEn,
    banks: banksEn,
    components: componentsEn,
    documents: documentsEn,
    errors: errorsEn,
    flow: flowEn,
    history: historyEn,
    landing: landingEn,
    organization: organizationEn,
    preferences: preferencesEn,
    profile: profileEn,
    roadmap: roadmapEn,
    routes: routesEn,
    shell: shellEn,
    systemStatus: systemStatusEn,
    users: usersEn,
    validation: validationEn,
  },
  [Locale.ES]: {
    about: aboutEs,
    audit: auditEs,
    auth: authEs,
    bankAccounts: bankAccountsEs,
    banks: banksEs,
    components: componentsEs,
    documents: documentsEs,
    errors: errorsEs,
    flow: flowEs,
    history: historyEs,
    landing: landingEs,
    organization: organizationEs,
    preferences: preferencesEs,
    profile: profileEs,
    roadmap: roadmapEs,
    routes: routesEs,
    shell: shellEs,
    systemStatus: systemStatusEs,
    users: usersEs,
    validation: validationEs,
  },
};
