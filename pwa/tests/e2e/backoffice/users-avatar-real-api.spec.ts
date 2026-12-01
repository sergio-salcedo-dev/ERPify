import { request, test, expect, type APIRequestContext } from "@playwright/test";
import { E2E_AVATAR_USER_EMAIL, E2E_AVATAR_USER_PASSWORD, VIEWPORT_DESKTOP } from "../constants";
import { apiBaseURL } from "../fixtures/api";
import { ensureLiveRecoverySecret } from "../fixtures/recovery-secret-api";

/**
 * Real-API E2E for the user avatar: the signed-in user sets, replaces and removes their own avatar from
 * their profile, and the register list and their detail, loaded afterwards in the same client, show each
 * state. The avatar is read through the owner-scoped route and served `no-store`, so a replacement shows
 * because its URL carries a new revision, never because the client knows an image id.
 *
 * Needs the full stack (`make docker.up.wait`); the write goes through Caddy to
 * `PUT|DELETE /api/v1/backoffice/users/{id}/avatar`. It signs in as its OWN seeded administrator
 * (`E2E_AVATAR_USER_*`) on a session of its own, never the shared per-worker one: the PHP probe
 * `UserAvatarThroughCaddyTest` writes the shared identity's avatar on the same stack, and the assertions
 * here (no avatar yet, exact revisions) would race it. The file runs serially and leaves the avatar removed.
 */
test.describe.configure({ mode: "serial" });

const AVATAR_USER_STATE = "tests/e2e/.auth/avatar-user.json";

// Two valid, distinct 1x1 PNGs, so a replace changes the bytes as well as the URL.
const PNG_A = Buffer.from(
  "iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==",
  "base64",
);
const PNG_B = Buffer.from(
  "iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M/wHwAEBgIApD5fRAAAAABJRU5ErkJggg==",
  "base64",
);

const SUSPENDABLE_EMAIL = "e2e-suspendable@erpify.test";

const upload = (name: string, buffer: Buffer) => ({ name, mimeType: "image/png", buffer });

interface UserRow {
  id: string;
  email: string;
  hasAvatar?: boolean;
}

test.describe("BackOffice - User avatar (real API)", () => {
  test.use({ viewport: VIEWPORT_DESKTOP, storageState: AVATAR_USER_STATE });

  let api: APIRequestContext;
  let self: UserRow;
  let other: UserRow;

  async function userByEmail(email: string): Promise<UserRow> {
    const response = await api.get(
      "/api/v1/backoffice/users" +
        `?filters[0][field]=email&filters[0][operator]=contains&filters[0][value]=${encodeURIComponent(
          email,
        )}&sort=email&limit=25`,
    );
    expect(response.ok()).toBe(true);
    const body = (await response.json()) as { data: UserRow[] };
    const found = body.data.find((row) => row.email === email);
    if (!found) throw new Error(`E2E user ${email} not found in the register read-side`);
    return found;
  }

  const avatarPath = () => `/api/v1/backoffice/users/${self.id}/avatar`;

  async function meHoldsAvatar(): Promise<boolean | undefined> {
    const response = await api.get("/api/v1/me");
    expect(response.ok()).toBe(true);
    return ((await response.json()) as { data: { hasAvatar?: boolean } }).data.hasAvatar;
  }

  test.beforeAll(async () => {
    // An empty inline state: the runner would otherwise load `AVATAR_USER_STATE` (set for the pages below)
    // into this context before the file exists.
    const login = await request.newContext({
      baseURL: apiBaseURL(),
      ignoreHTTPSErrors: true,
      storageState: { cookies: [], origins: [] },
    });
    const response = await login.post("/api/v1/backoffice/login", {
      data: { email: E2E_AVATAR_USER_EMAIL, password: E2E_AVATAR_USER_PASSWORD },
      headers: { "Content-Type": "application/json", Origin: apiBaseURL() },
    });
    if (response.status() !== 204) {
      throw new Error(
        `login for ${E2E_AVATAR_USER_EMAIL} failed (${response.status()}) — is it seeded? ` +
          `\`make pwa.test.e2e\` seeds it before Playwright starts; body: ${await response.text()}`,
      );
    }
    await login.storageState({ path: AVATAR_USER_STATE });
    await login.dispose();

    api = await request.newContext({
      baseURL: apiBaseURL(),
      ignoreHTTPSErrors: true,
      storageState: AVATAR_USER_STATE,
    });
    // An administrator holding no recovery secret meets the enrolment step instead of any back-office page.
    await ensureLiveRecoverySecret(api, E2E_AVATAR_USER_PASSWORD);
    self = await userByEmail(E2E_AVATAR_USER_EMAIL);
    other = await userByEmail(SUSPENDABLE_EMAIL);
    // A previous run may have left one: start from none (idempotent, 204 either way).
    await api.delete(avatarPath());
  });

  test.afterAll(async () => {
    await api.delete(avatarPath());
    // Best-effort, like the worker fixture's teardown: the session row self-cleans by TTL otherwise.
    await api.post("/api/v1/sessions/revoke-current", { headers: { Origin: apiBaseURL() } });
    await api.dispose();
  });

  test("a user holding no avatar sees the initials monogram and an upload on their profile", async ({
    page,
  }) => {
    // `/me` already says none is held, so the profile has nothing to read: no request to the owner route.
    const avatarReads: string[] = [];
    page.on("request", (request) => {
      if (request.url().includes(avatarPath())) avatarReads.push(request.url());
    });

    await page.goto("/backoffice/profile");

    const field = page.getByTestId("account-profile__avatar-field");
    await expect(field).toBeVisible();
    await expect(
      page.getByTestId("account-profile__avatar-field__preview__placeholder"),
    ).toBeVisible();
    await expect(page.getByTestId("account-profile__avatar-field__pick")).toHaveAttribute(
      "aria-label",
      "Upload",
    );
    await expect(page.getByTestId("account-profile__avatar-field__remove")).toHaveCount(0);
    expect(avatarReads).toEqual([]);
    expect(await meHoldsAvatar()).toBe(false);
    expect((await api.get(avatarPath())).status()).toBe(404);
  });

  test("set, replace and remove through the profile, and the list and the detail follow", async ({
    page,
  }) => {
    await page.goto("/backoffice/profile");
    const preview = page.getByTestId("account-profile__avatar-field__preview");
    const input = page.getByTestId("account-profile__avatar-field__input");
    const image = page.getByTestId("account-profile__avatar-field__preview__image");

    // Set: the preview loads from the owner route, at a revision the client minted.
    await input.setInputFiles(upload("a.png", PNG_A));
    await expect(preview).toHaveAttribute("data-image-state", "loaded");
    await expect(image).toHaveAttribute(
      "src",
      /\/api\/v1\/backoffice\/users\/[0-9a-f-]{36}\/avatar\?v=1$/,
    );
    const first = await api.get(avatarPath());
    expect(first.status()).toBe(200);
    expect(first.headers()["cache-control"]).toContain("no-store");
    const firstBytes = await first.body();
    expect(await meHoldsAvatar()).toBe(true);

    // Replace: a new URL, and different bytes behind the same path.
    await input.setInputFiles(upload("b.png", PNG_B));
    await expect(image).toHaveAttribute("src", /\?v=2$/);
    await expect(preview).toHaveAttribute("data-image-state", "loaded");
    const second = await api.get(avatarPath());
    expect(second.status()).toBe(200);
    expect((await second.body()).equals(firstBytes)).toBe(false);

    // The detail, loaded afterwards, offers the user the control, seeded as holding one.
    await page.goto(`/backoffice/users/${self.id}`);
    await expect(page.getByTestId("users-detail")).toHaveAttribute("data-state", "ready");
    await expect(page.getByTestId("users-detail__avatar-field__remove")).toBeVisible();
    await expect(page.getByTestId("users-detail__avatar-field__preview")).toHaveAttribute(
      "data-image-state",
      "loaded",
    );

    // So does the list.
    await page.goto("/backoffice/users");
    await expect(page.getByTestId("users-list")).toHaveAttribute("data-state", "ready");
    await page.getByTestId("users-filters__email").fill(E2E_AVATAR_USER_EMAIL);
    await expect(page.getByTestId(`users-table__avatar-${self.id}`)).toHaveAttribute(
      "data-image-state",
      "loaded",
    );

    // Remove.
    await page.goto("/backoffice/profile");
    await page.getByTestId("account-profile__avatar-field__remove").click();
    await expect(page.getByTestId("account-profile__avatar-field__remove")).toHaveCount(0);
    await expect(
      page.getByTestId("account-profile__avatar-field__preview__placeholder"),
    ).toBeVisible();
    expect(await meHoldsAvatar()).toBe(false);
    expect((await api.get(avatarPath())).status()).toBe(404);

    await page.goto("/backoffice/users");
    await page.getByTestId("users-filters__email").fill(E2E_AVATAR_USER_EMAIL);
    await expect(page.getByTestId(`users-table__avatar-${self.id}__placeholder`)).toBeVisible();
    await expect(page.getByTestId(`users-table__avatar-${self.id}__image`)).toHaveCount(0);
  });

  test("another user's detail shows no control, and no write is allowed on their avatar", async ({
    page,
  }) => {
    await page.goto(`/backoffice/users/${other.id}`);

    await expect(page.getByTestId("users-detail")).toHaveAttribute("data-state", "ready");
    await expect(page.getByTestId("users-detail__avatar")).toBeVisible();
    await expect(page.getByTestId("users-detail__avatar-field")).toHaveCount(0);

    const refused = await api.put(`/api/v1/backoffice/users/${other.id}/avatar`, {
      data: PNG_A,
      headers: { "Content-Type": "image/png" },
    });
    expect(refused.status()).toBe(403);
  });
});
