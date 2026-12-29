import { expect, request, type APIRequestContext, type Browser } from "@playwright/test";

/** The inbox the development stack delivers into; a worktree's stack publishes it on another port. */
function mailpitBaseURL(): string {
  return process.env.PLAYWRIGHT_MAILPIT_URL?.trim() || "http://localhost:8025";
}

async function tokenMailedTo(email: string): Promise<string> {
  const inbox = await request.newContext({ baseURL: mailpitBaseURL() });
  let token = "";

  try {
    await expect(async () => {
      const found = await inbox.get(
        `/api/v1/search?query=${encodeURIComponent(`to:"${email}"`)}&limit=1`,
      );
      const [message] = ((await found.json()) as { messages: { ID: string }[] }).messages;
      expect(message, `the invitation of ${email} has arrived`).toBeDefined();
      const body = await inbox.get(`/api/v1/message/${message.ID}`);
      const { Text: text } = (await body.json()) as { Text: string };
      token = decodeURIComponent(/accept-invitation[^\s]*?token=([^\s&]+)/.exec(text)?.[1] ?? "");
      expect(token, "the mail carries the link").not.toBe("");
    }).toPass({ timeout: 15_000 });
  } finally {
    await inbox.dispose();
  }

  return token;
}

/**
 * Somebody the administrator invites and who accepts on the page the mail opens, so they are a member with an account
 * and not a pending row. They have a browser of their own: accepting signs them in.
 */
export async function admitMember(
  browser: Browser,
  administrator: APIRequestContext,
  email: string,
): Promise<void> {
  const invited = await administrator.post("/api/v1/backoffice/invitations", {
    data: { email, roles: ["VIEWER"] },
  });
  expect(invited.ok()).toBe(true);
  const token = await tokenMailedTo(email);
  const theirs = await browser.newContext({ storageState: { cookies: [], origins: [] } });

  try {
    const page = await theirs.newPage();
    await page.goto(`/accept-invitation?token=${encodeURIComponent(token)}`);
    await page.getByTestId("accept-invitation-form__password").fill("e2eMemberPassword123");
    await page.getByTestId("accept-invitation-form__submit").click();
    await expect(page.getByTestId("accept-invitation__success")).toBeVisible({ timeout: 30_000 });
  } finally {
    await theirs.close();
  }
}
