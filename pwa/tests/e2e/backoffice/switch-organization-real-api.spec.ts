import { createHash, X509Certificate } from "node:crypto";
import { connect } from "node:tls";

import { chromium, expect, test, type Page } from "@playwright/test";

import { E2E_TWO_ORGS_USER_EMAIL, E2E_TWO_ORGS_USER_PASSWORD } from "../constants";
import { apiBaseURL } from "../fixtures/api";
import { uniqueRunPrefix } from "../fixtures/banks-real-api";

/**
 * What the browser itself does on a change of organization, over the live API: it holds a logo for an hour, and a page
 * that asks for the same address after the change must be answered by the server and not by that copy. No request of
 * the API client's could show it, because it keeps no cache.
 */
const LOGO =
  "iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==";

/**
 * Chromium keeps nothing that arrived over a certificate it was told to put up with, so the suite's browser holds no
 * logo at all. Naming the key of the stack's own certificate makes it a good one, and the copy is kept as in
 * production.
 */
const trustTheStack = (): Promise<string> =>
  new Promise((resolve, reject) => {
    const { hostname, port } = new URL(apiBaseURL());
    const socket = connect(
      {
        host: hostname,
        port: Number(port || 443),
        servername: hostname,
        rejectUnauthorized: false,
      },
      () => {
        const key = new X509Certificate(socket.getPeerCertificate().raw).publicKey;
        socket.end();
        const pin = createHash("sha256")
          .update(key.export({ type: "spki", format: "der" }))
          .digest("base64");
        resolve(`--ignore-certificate-errors-spki-list=${pin}`);
      },
    );
    socket.once("error", reject);
  });

interface Answer {
  readonly status: number;
  readonly body: { data?: Record<string, unknown> } | null;
}

interface WhoAmI {
  readonly sessionTag: string;
  readonly memberships: readonly { readonly id: string; readonly active: boolean }[];
}

const call = (page: Page, method: string, path: string, tag?: string, payload?: object) =>
  page.evaluate(
    async ([method, path, tag, payload]): Promise<Answer> => {
      const response = await fetch(path, {
        method,
        headers: {
          Accept: "application/json",
          ...(payload && { "Content-Type": "application/json" }),
          ...(tag && { "X-Session-Tag": tag }),
        },
        ...(payload && { body: JSON.stringify(payload) }),
      });
      const text = await response.text();
      const isJson = response.headers.get("Content-Type")?.includes("json") ?? false;

      return { status: response.status, body: isJson && text !== "" ? JSON.parse(text) : null };
    },
    [method, path, tag, payload] as const,
  );

const whoAmI = async (page: Page): Promise<WhoAmI> =>
  (await call(page, "GET", "/api/v1/me")).body?.data as unknown as WhoAmI;

/** By its place among the person's own, which the API lists from the one they joined first. */
async function workIn(page: Page, position: 0 | 1): Promise<WhoAmI> {
  const me = await whoAmI(page);
  const answer = await call(page, "POST", "/api/v1/sessions/switch-organization", me.sessionTag, {
    membershipId: me.memberships[position].id,
  });
  expect(answer.status).toBe(204);

  return whoAmI(page);
}

const readLogo = (page: Page, path: string, cache: RequestCache = "default") =>
  page.evaluate(
    async ([path, cache]) => (await fetch(path, { cache, mode: "same-origin" })).status,
    [path, cache] as const,
  );

test("a logo the browser holds is not shown in the organization the person changes to", async ({
  launchOptions,
}) => {
  const browser = await chromium.launch({ ...launchOptions, args: [await trustTheStack()] });
  const page = await browser.newPage({ baseURL: apiBaseURL() });
  // Any page of the origin will do: the requests are made from inside it.
  await page.goto("/api/v1/health");
  const signedIn = await call(page, "POST", "/api/v1/backoffice/login", undefined, {
    email: E2E_TWO_ORGS_USER_EMAIL,
    password: E2E_TWO_ORGS_USER_PASSWORD,
  });
  expect(signedIn.status).toBe(204);
  const first = await workIn(page, 0);
  const name = uniqueRunPrefix("Switch");
  const created = await call(page, "POST", "/api/v1/backoffice/banks", first.sessionTag, {
    name,
    shortName: name.slice(-40),
  });
  expect(created.status).toBe(201);
  const bankId = String(created.body?.data?.id);
  const bank = `/api/v1/backoffice/banks/${bankId}`;

  try {
    const uploaded = await page.evaluate(
      async ([path, logo, tag]) =>
        (
          await fetch(path, {
            method: "PUT",
            headers: { "Content-Type": "image/png", "X-Session-Tag": tag },
            body: Uint8Array.from(atob(logo), (character) => character.charCodeAt(0)),
          })
        ).status,
      [`${bank}/logo`, LOGO, first.sessionTag] as const,
    );
    expect(uploaded).toBeLessThan(300);
    const { body } = await call(page, "GET", bank, first.sessionTag);
    const logo = `/api/v1/images/${String(body?.data?.logoImageId)}`;
    expect(await readLogo(page, logo)).toBe(200);
    // Answered with no request: the browser really holds it, or the last expectation would prove nothing.
    expect(await readLogo(page, logo, "only-if-cached")).toBe(200);

    await workIn(page, 1);

    expect(await readLogo(page, logo)).toBe(404);
  } finally {
    const back = await workIn(page, 0);
    await call(page, "DELETE", bank, back.sessionTag);
    await browser.close();
  }
});
