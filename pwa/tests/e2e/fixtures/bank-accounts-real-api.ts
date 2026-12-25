import { randomInt } from "node:crypto";
import type { APIRequestContext, APIResponse } from "@playwright/test";

const BANK_ACCOUNTS_PATH = "/api/v1/backoffice/bank-accounts";
const JSON_BODY = { "Content-Type": "application/json" };

/** A valid German IBAN for a random account number, so parallel runs never collide on it. */
function randomIban(): string {
  const bban = `37040044${String(randomInt(0, 10_000_000_000)).padStart(10, "0")}`;
  // Move the country code and "00" to the end, letters as numbers (D=13, E=14), then mod 97.
  const numeric = `${bban}131400`;
  let remainder = 0;
  for (const digit of numeric) remainder = (remainder * 10 + Number(digit)) % 97;
  return `DE${String(98 - remainder).padStart(2, "0")}${bban}`;
}

/** What a cleanup does, by the words that name it when it fails. */
export type CleanupStep = readonly [label: string, run: () => Promise<APIResponse | void>];

/**
 * Removes what a run created, then disposes of its context. Best effort: a step that fails or is refused is
 * told in the log and never keeps the next from running, nor reds a run that already passed.
 */
export async function cleanUp(
  scope: string,
  api: APIRequestContext,
  steps: readonly CleanupStep[],
): Promise<void> {
  try {
    for (const [label, run] of steps) {
      try {
        const answer = await run();
        // A refused request resolves rather than throwing, so its status is read here.
        if (answer && !answer.ok()) {
          console.warn(`[${scope}] ${label} answered ${answer.status()}: ${await answer.text()}`);
        }
      } catch (error: unknown) {
        console.warn(`[${scope}] ${label} failed:`, error);
      }
    }
  } finally {
    await api.dispose();
  }
}

/** Files an active account in `bankId` through the API and answers its id. */
export async function createBankAccount(
  api: APIRequestContext,
  bankId: string,
  holderName: string,
): Promise<string> {
  const response = await api.post(BANK_ACCOUNTS_PATH, {
    data: { bankId, holderName, iban: randomIban(), bic: null, alias: null, currency: "EUR" },
    headers: JSON_BODY,
  });
  if (!response.ok()) {
    throw new Error(
      `POST ${BANK_ACCOUNTS_PATH} failed (${response.status()}): ${await response.text()}`,
    );
  }
  return ((await response.json()) as { data: { id: string } }).data.id;
}

/** Only a closed account can be deleted, so its removal is these two calls, in this order. */
export function closeBankAccount(api: APIRequestContext, id: string): Promise<APIResponse> {
  return api.patch(`${BANK_ACCOUNTS_PATH}/${id}/status`, {
    data: { status: "CLOSED" },
    headers: JSON_BODY,
  });
}

export function deleteBankAccount(api: APIRequestContext, id: string): Promise<APIResponse> {
  return api.delete(`${BANK_ACCOUNTS_PATH}/${id}`);
}
