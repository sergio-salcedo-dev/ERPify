import { createHash, randomInt } from "node:crypto";
import { readFile } from "node:fs/promises";
import {
  test,
  expect,
  type APIRequestContext,
  type APIResponse,
} from "../fixtures/authenticatedTest";
import { E2E_USER_PASSWORD, VIEWPORT_DESKTOP } from "../constants";
import {
  createApiContext,
  createBank,
  deleteBank,
  uniqueRunPrefix,
} from "../fixtures/banks-real-api";

const BANK_ACCOUNTS_PATH = "/api/v1/backoffice/bank-accounts";
const DOCUMENTS_PATH = "/api/v1/documents";
const CONTENT_ROUTE = /\/api\/v1\/documents\/uploads\/[^/?]+\/content\?/;

/** The surface's test ids, in one place so the spec reads as the flow it drives. */
const ID = {
  empty: "bank-accounts-detail__evidence-empty",
  input: "bank-accounts-detail__evidence-input",
  progress: "bank-accounts-detail__evidence-progress",
  finishing: "bank-accounts-detail__evidence-finishing",
  refresh: "bank-accounts-detail__evidence-refresh",
  detachConfirm: "bank-accounts-detail__evidence-detach-confirm",
  itemPrefix: "bank-accounts-detail__evidence-item-",
  state: (linkId: string) => `bank-accounts-detail__evidence-state-${linkId}`,
  download: (linkId: string) => `bank-accounts-detail__evidence-download-${linkId}`,
  detach: (linkId: string) => `bank-accounts-detail__evidence-detach-${linkId}`,
} as const;

/**
 * Real-API E2E for bank-account evidence, through Caddy: an ADMIN files a multi-MiB original from the
 * account's detail screen — the declare, then the raw-body PUT — attaches it, reads it back once the
 * scan has passed it, and detaches it. What no unit or functional test sees is the browser's own
 * request: an exact `Content-Length` on a streamed `File` body, the filename in its query, the
 * bytes the server stored (its receipt's size and sha256), and whether the PWA decodes what the API
 * answers at each step.
 *
 * Needs the full dev stack, which is what CI's `pwa-e2e` job starts: ingest and read are open in
 * dev, and the dev stack binds a fake scanner that answers clean, so the once-a-minute documents
 * sweep moves the document to `ready`. Detaching leaves the document filed (that is its contract),
 * so the run erases it through the API afterwards, password re-proved, then removes the account and
 * the bank.
 */
test.describe.configure({ mode: "serial" });

/** A valid German IBAN for a random account number, so parallel runs never collide on it. */
function randomIban(): string {
  const bban = `37040044${String(randomInt(0, 10_000_000_000)).padStart(10, "0")}`;
  // Move the country code and "00" to the end, letters as numbers (D=13, E=14), then mod 97.
  const numeric = `${bban}131400`;
  let remainder = 0;
  for (const digit of numeric) remainder = (remainder * 10 + Number(digit)) % 97;
  return `DE${String(98 - remainder).padStart(2, "0")}${bban}`;
}

/**
 * Non-ASCII, spaces and parentheses, so the query encoding is exercised, yet inside the download
 * allowlist (`safeDownloadName`), so the saved file is named from it and the name can be asserted.
 */
const FILENAME = "Certificado de titularidad (copia é) 2026.txt";

/** Several MiB, so the body is genuinely streamed rather than fitting in one write. */
const BYTES = Buffer.alloc(5 * 1024 * 1024, "evidence ");

function isApiResponse(value: unknown): value is APIResponse {
  return (
    typeof value === "object" &&
    value !== null &&
    typeof (value as { ok?: unknown }).ok === "function" &&
    typeof (value as { status?: unknown }).status === "function"
  );
}

test.describe("BackOffice - Bank account evidence (real API)", () => {
  test.use({ viewport: VIEWPORT_DESKTOP });

  const runPrefix = uniqueRunPrefix("Evidence");
  let api: APIRequestContext;
  let bankId: string;
  let accountId: string;
  let documentId: string | undefined;

  test.beforeAll(async ({ workerStorageState }) => {
    api = await createApiContext(workerStorageState);
    const bank = await createBank(api, `${runPrefix} Bank`, runPrefix.slice(-40));
    bankId = bank.id;
    const response = await api.post(BANK_ACCOUNTS_PATH, {
      data: {
        bankId,
        holderName: `${runPrefix} Holder`,
        iban: randomIban(),
        bic: null,
        alias: null,
        currency: "EUR",
      },
      headers: { "Content-Type": "application/json" },
    });
    if (!response.ok()) {
      throw new Error(
        `POST ${BANK_ACCOUNTS_PATH} failed (${response.status()}): ${await response.text()}`,
      );
    }
    accountId = ((await response.json()) as { data: { id: string } }).data.id;
  });

  test.afterAll(async () => {
    // Best effort, each step independent: a failed erase must not skip the account's removal.
    const steps: [string, () => Promise<unknown>][] = [];
    if (documentId !== undefined) {
      const id = documentId;
      steps.push([
        `erase document ${id}`,
        () =>
          api.post(`${DOCUMENTS_PATH}/${id}/erase`, {
            data: { reason: "uploaded_in_error", currentPassword: E2E_USER_PASSWORD },
            headers: { "Content-Type": "application/json" },
          }),
      ]);
    }
    steps.push(
      [
        `close account ${accountId}`,
        () =>
          api.patch(`${BANK_ACCOUNTS_PATH}/${accountId}/status`, {
            data: { status: "CLOSED" },
            headers: { "Content-Type": "application/json" },
          }),
      ],
      [`delete account ${accountId}`, () => api.delete(`${BANK_ACCOUNTS_PATH}/${accountId}`)],
      [`delete bank ${bankId}`, () => deleteBank(api, bankId)],
    );
    for (const [label, step] of steps) {
      try {
        const outcome = await step();
        // A refused request resolves rather than throwing, so its status is read here.
        if (isApiResponse(outcome) && !outcome.ok()) {
          console.warn(
            `[bank-account-evidence-real-api] ${label} answered ${outcome.status()}: ${await outcome.text()}`,
          );
        }
      } catch (error: unknown) {
        console.warn(`[bank-account-evidence-real-api] ${label} failed:`, error);
      }
    }
    await api.dispose();
  });

  test("files, attaches, reads back and detaches an original through the real stack", async ({
    page,
  }) => {
    // The scan is a once-a-minute sweep, so `ready` lands up to a minute after the upload (plus the
    // tick in flight); the default 30 s budget would race it. This bounds the wait instead.
    test.setTimeout(240_000);

    // The upload's stage labels live for as long as their stage, which on a local stack can be
    // shorter than one assertion poll. Record every evidence test id that ever enters the document,
    // so the flow is asserted on what was shown rather than on catching it at the right instant.
    await page.addInitScript(() => {
      const seen = new Set<string>();
      (window as unknown as { __evidenceSeen: Set<string> }).__evidenceSeen = seen;
      new MutationObserver(() => {
        for (const element of document.querySelectorAll("[data-testid]")) {
          const id = element.getAttribute("data-testid");
          if (id?.startsWith("bank-accounts-detail__evidence-")) seen.add(id);
        }
      }).observe(document, { childList: true, subtree: true });
    });
    const seen = (): Promise<string[]> =>
      page.evaluate(() => [
        ...(window as unknown as { __evidenceSeen: Set<string> }).__evidenceSeen,
      ]);

    // Holds the PUT a moment once the body is in, so the "Finishing upload…" stage is observable,
    // then lets it through untouched.
    await page.route(CONTENT_ROUTE, async (route) => {
      await new Promise((resolve) => setTimeout(resolve, 1_000));
      await route.continue();
    });

    await page.goto(`/backoffice/bank-accounts/${accountId}`);
    await expect(page.getByTestId(ID.empty)).toBeVisible({ timeout: 15_000 });

    const putRequest = page.waitForRequest(
      (request) => request.method() === "PUT" && CONTENT_ROUTE.test(request.url()),
    );
    const putResponse = page.waitForResponse(
      (response) => response.request().method() === "PUT" && CONTENT_ROUTE.test(response.url()),
    );
    await page.getByTestId(ID.input).setInputFiles({
      name: FILENAME,
      mimeType: "text/plain",
      buffer: BYTES,
    });

    const request = await putRequest;
    expect(new URL(request.url()).search).toBe(`?filename=${encodeURIComponent(FILENAME)}`);
    // Chromium sets a Blob body's headers below the layer Playwright reports them from (measured on
    // CI: `content-length` is absent from `allHeaders()`), so length and bytes are proven on the
    // server side instead.

    // The server's receipt is the proof of length and bytes: the route answers 201 only to a body
    // whose `Content-Length` equals the declared size, and the digest is the sha256 of what it stored.
    const response = await putResponse;
    expect(response.status()).toBe(201);
    const filed = (await response.json()) as {
      data: { id: string; digest: string; sizeBytes: number };
    };
    documentId = filed.data.id;
    expect(filed.data.sizeBytes).toBe(BYTES.length);
    expect(filed.data.digest).toBe(createHash("sha256").update(BYTES).digest("hex"));

    const items = page.locator(`[data-testid^="${ID.itemPrefix}"]`);
    await expect(items).toHaveCount(1);
    await expect(items.first()).toContainText(FILENAME);
    // The progress bar was shown while sending, then the finishing stage while the server filed it.
    expect(await seen()).toEqual(expect.arrayContaining([ID.progress, ID.finishing]));

    const linkId = (await items.first().getAttribute("data-testid"))?.replace(ID.itemPrefix, "");
    expect(linkId).toMatch(/^[0-9a-f-]{36}$/);
    if (linkId === undefined) throw new Error("the evidence row carries no link id");

    // The dev scanner answers clean on the minute sweep; the list reports it on the next load,
    // which the section's own Refresh control asks for — no page reload.
    const state = page.getByTestId(ID.state(linkId));
    await expect(async () => {
      await page.getByTestId(ID.refresh).click();
      await expect(state).toHaveText("Ready", { timeout: 5_000 });
    }).toPass({ timeout: 180_000, intervals: [5_000] });

    const downloadEvent = page.waitForEvent("download");
    await page.getByTestId(ID.download(linkId)).click();
    const download = await downloadEvent;
    expect(download.suggestedFilename()).toBe(FILENAME);
    expect((await readFile(await download.path())).equals(BYTES)).toBe(true);

    await page.getByTestId(ID.detach(linkId)).click();
    await page.getByTestId(ID.detachConfirm).click();
    await expect(page.getByTestId(ID.empty)).toBeVisible();
    await expect(items).toHaveCount(0);
  });
});
