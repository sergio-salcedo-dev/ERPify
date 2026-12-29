/** Timeouts for async UI (API health checks, etc.). */
export const HEALTH_CHECK_TIMEOUT_MS = 30_000;

/**
 * E2E user. The whole `/api` is default-deny, so both the PWA's in-browser fetches and the direct
 * seed/cleanup request contexts need a session cookie. The `authenticatedTest` fixture mints one session per
 * Playwright worker by POSTing these credentials to the public `json_login` endpoint; the `logout.spec.ts`
 * sign-out tests log in through the UI with them on their own throwaway session. Keep these in sync with the
 * `E2E_USER_*` seed in `make/pwa.mk` (which creates the user in the stack before the run).
 */
export const E2E_USER_EMAIL = "e2e@erpify.test";
export const E2E_USER_PASSWORD = "e2ePassword123";

/**
 * The identity that redeems a recovery secret in `recovery-redeemed-notice-real-api.spec.ts`. Never the
 * user above: a redemption signs out every other session of the account, so redeeming as the shared
 * administrator would revoke the per-worker session every sibling spec is running on. Seeded as a second
 * installation administrator by the `E2E_RECOVERY_*` line of `make/pwa.mk` — keep the values in sync.
 */
export const E2E_RECOVERY_USER_EMAIL = "e2e-recovery@erpify.test";
export const E2E_RECOVERY_USER_PASSWORD = "e2eRecoveryPassword123";

/**
 * The identity `users-avatar-real-api.spec.ts` sets and clears the avatar of. Never the shared administrator
 * above: the PHP probe `UserAvatarThroughCaddyTest` writes THAT identity's avatar on the same stack, and
 * `make -j` runs both lanes at once, so sharing it would race the spec's "no avatar yet" and exact-revision
 * assertions. Seeded as another installation administrator by the `E2E_AVATAR_*` line of `make/pwa.mk` — keep
 * the values in sync.
 */
export const E2E_AVATAR_USER_EMAIL = "e2e-avatar@erpify.test";
export const E2E_AVATAR_USER_PASSWORD = "e2eAvatarPassword123";

/**
 * The identity `second-factor-real-api.spec.ts` turns two-step verification on and off for. Never the shared
 * administrator above: once its factor is on every sign-in needs a code, which the per-worker session mint cannot
 * give, and the enrolment's confirmation ends every other session of the account. Seeded as another installation
 * administrator by the `E2E_TOTP_*` line of `make/pwa.mk` — keep the values in sync.
 */
export const E2E_TOTP_USER_EMAIL = "e2e-totp@erpify.test";
export const E2E_TOTP_USER_PASSWORD = "e2eTotpPassword123";

/**
 * The identity `language-real-api.spec.ts` chooses a language for. Never the shared administrator above: a stored
 * language decides the language of every page that identity opens on any device, so every sibling spec would be
 * running in whatever this one stored last. Seeded as another installation administrator by the `E2E_LANGUAGE_*`
 * line of `make/pwa.mk` — keep the values in sync.
 */
export const E2E_LANGUAGE_USER_EMAIL = "e2e-language@erpify.test";
export const E2E_LANGUAGE_USER_PASSWORD = "e2eLanguagePassword123";

export const VIEWPORT_DESKTOP = { width: 1280, height: 720 } as const;
export const VIEWPORT_MOBILE = { width: 390, height: 844 } as const;

/**
 * Two people who belong to the two seeded organizations, by the `E2E_TWO_ORGS_*` and `E2E_CHOOSER_*` lines of
 * `make/pwa.mk` — keep the values in sync. The first is an administrator of the first organization and a viewer of the
 * second, and signs in to the first without being asked. The second is an administrator of both and is asked where to
 * work at their first sign-in of a run, and at no later one: a retried spec finds the question answered.
 */
export const E2E_TWO_ORGS_USER_EMAIL = "e2e-two-orgs@erpify.test";
export const E2E_TWO_ORGS_USER_PASSWORD = "e2eTwoOrgsPassword123";
export const E2E_CHOOSER_USER_EMAIL = "e2e-chooser@erpify.test";
export const E2E_CHOOSER_USER_PASSWORD = "e2eChooserPassword123";
export const E2E_SECOND_ORGANIZATION_NAME = "E2E-Second-Organization";
